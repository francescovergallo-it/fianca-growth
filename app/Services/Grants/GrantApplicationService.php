<?php

namespace App\Services\Grants;

use App\Enums\AuditAction;
use App\Enums\GrantApplicationStatus;
use App\Enums\GrantPhase;
use App\Jobs\ProvisionDriveFolders;
use App\Jobs\SyncToNotion;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantApplicationPhase;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\NotionSyncLink;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Audit\AuditLogger;
use App\Services\Grants\Validation\GrantValidationService;
use App\Services\Mandates\BillingLedger;
use App\Services\Mandates\MandateService;
use App\Services\Notifications\ClientNotifier;
use App\Services\Users\UserProvisioningService;
use App\Services\Work\WorkAssignmentAlerts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Creazione, aggiornamento e avanzamento delle pratiche.
 *
 * Due comportamenti meritano attenzione perché sono quelli che fanno
 * risparmiare lavoro allo studio:
 *
 * 1. Alla creazione, la pratica si porta dietro l'elenco dei documenti che il
 *    bando chiede. Senza, qualcuno dovrebbe riscriverlo a mano per ogni
 *    pratica, e lo riscriverebbe diverso ogni volta.
 *
 * 2. I documenti «aziendali» (visura, bilancio, statuto) si collegano da soli
 *    se in archivio ce n'è uno valido. È il motivo per cui un cliente con
 *    cinque bandi aperti carica la visura una volta sola.
 */
class GrantApplicationService
{
    /**
     * Esito dell'ultima create/update: true se nominare il responsabile gli ha
     * dato ADESSO l'accesso al cliente. Il controller lo legge subito dopo, per
     * dire «Ora vede questo cliente» solo quando è vero.
     */
    public bool $lastOwnerAccessGranted = false;

    public function __construct(
        private readonly GrantApplicationStateMachine $stateMachine,
        private readonly AuditLogger $audit,
        private readonly ClientNotifier $notifier,
        private readonly StateAidLedger $aidLedger,
        private readonly MandateService $mandates,
        private readonly BillingLedger $billing,
        private readonly UserProvisioningService $provisioning,
        private readonly WorkAssignmentAlerts $assignmentAlerts,
        private readonly GrantPhaseService $phases,
        private readonly AlertEngine $alerts,
        private readonly GrantValidationService $validation,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): GrantApplication
    {
        $this->lastOwnerAccessGranted = false;

        $creata = DB::transaction(function () use ($data, $actor): GrantApplication {
            $application = new GrantApplication;
            $application->fill($this->attributes($data));
            $this->assertProgramOfSameTenant($application);

            // Il punto unico da cui passa ogni pratica nuova, da ogni percorso.
            if ($application->program !== null) {
                $this->validation->assertUsable($application->program);
            }

            // Una pratica nasce sempre allo stato iniziale: lo stato lo si
            // fa avanzare dalle transizioni, che hanno le precondizioni.
            $application->status = GrantApplicationStatus::Richiesta;
            $application->requested_at = $data['requested_at'] ?? Carbon::today();
            $application->created_by = $actor->id;
            $application->updated_by = $actor->id;
            $application->save();

            $this->recordStatusChange(
                $application,
                null,
                GrantApplicationStatus::Richiesta,
                $actor,
                'Pratica creata.'
            );

            // Alla nascita è aperta solo la «Domanda».
            $application->phases()->create([
                'phase' => GrantPhase::Application,
                'opened_by' => $actor->id,
                'opened_at' => Carbon::now(),
            ]);

            $this->syncRequiredDocuments($application, $actor);
            $this->grantOwnerAccess($application, $actor);

            $this->audit->log(
                action: AuditAction::GrantApplicationCreated,
                subject: $application,
                meta: [
                    'code' => $application->code,
                    'program' => $application->program?->name,
                ],
                actor: $actor,
                clientId: $application->client_id,
            );

            return $application->fresh() ?? $application;
        });

        /*
         * L'archivio su Drive si accoda DOPO la transazione.
         *
         * Dentro, il job partirebbe prima che la pratica sia visibile agli
         * altri processi: il worker la cercherebbe e non la troverebbe.
         */
        ProvisionDriveFolders::queueFor(
            ProvisionDriveFolders::TARGET_APPLICATION,
            $creata->id
        );

        // Se nasce già con un responsabile, apre il suo filo di avvisi (fuori
        // dalla transazione, come le altre notifiche).
        if ($creata->owner_user_id !== null) {
            $this->assignmentAlerts->sync($creata, $creata->owner, $actor);
        }

        return $creata;
    }

    /**
     * Una pratica gestita finora fuori da Growth: nasce nello stato in cui è già.
     *
     * Non passa dalle condizioni dei passaggi, che chiedono i documenti prima di
     * andare avanti: qui i documenti arrivano dopo. Il cliente non riceve avvisi
     * per passi fatti mesi fa, e nessuna data si inventa.
     *
     * @param  array<string, mixed>  $data
     */
    public function registerExisting(array $data, GrantApplicationStatus $status, User $actor): GrantApplication
    {
        if (! in_array($status, GrantApplicationStatus::registrable(), true)) {
            throw new RuntimeException("Una pratica «{$status->label()}» non si registra da qui.");
        }

        // La richiesta non può risultare di oggi se la domanda è già partita.
        $data['requested_at'] ??= collect([$data['submitted_at'] ?? null, $data['granted_at'] ?? null])->filter()->min();

        return DB::transaction(function () use ($data, $status, $actor): GrantApplication {
            $application = $this->create($data, $actor);
            $from = $application->status;

            $application->status = $status;
            $application->import_started_at = $status->documentPhase() === GrantPhase::Application ? null : Carbon::now();
            $application->save();

            $this->recordStatusChange($application, $from, $status, $actor, 'Pratica già avviata, registrata in questo stato.');

            if ($status->isGranted()) {
                $this->phases->openAfterGrant($application, $actor);
            }

            if ($status === GrantApplicationStatus::SalInCorso) {
                $this->phases->openForInterimReport($application, $actor);
            }

            if ($status === GrantApplicationStatus::RendicontazioneFinale && ! $this->phases->isOpen($application, GrantPhase::FinalReport)) {
                $this->phases->openByOperator($application, GrantPhase::FinalReport, $actor);
            }

            $this->syncRequiredDocuments($application, $actor);
            $this->syncPhaseAlerts($application);

            return $application->fresh() ?? $application;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(GrantApplication $application, array $data, User $actor): GrantApplication
    {
        $this->lastOwnerAccessGranted = false;

        // Si guardano PRIMA di riempire: l'accesso e il filo di avvisi vanno
        // mossi solo quando il responsabile cambia davvero. Altrimenti una
        // modifica qualsiasi della pratica ridarebbe l'accesso a chi l'admin
        // aveva appena tolto a mano.
        $ownerChanged = array_key_exists('owner_user_id', $data)
            && (int) $data['owner_user_id'] !== (int) $application->owner_user_id;

        $previousOwnerId = $application->owner_user_id;

        $updated = DB::transaction(function () use ($application, $data, $actor, $ownerChanged): GrantApplication {
            $programChanged = array_key_exists('grant_program_id', $data)
                && (int) $data['grant_program_id'] !== (int) $application->grant_program_id;

            $previousProgram = $programChanged ? $application->program()->first() : null;

            $application->fill($this->attributes($data));
            $application->updated_by = $actor->id;

            if ($programChanged) {
                $application->unsetRelation('program');
                $this->assertProgramOfSameTenant($application);

                // Altrimenti basterebbe aprirla su un bando validato e spostarla.
                if ($application->program !== null) {
                    $this->validation->assertUsable($application->program);
                }
            }

            $application->save();

            if ($programChanged) {
                $this->changeProgram($application, $previousProgram, (string) ($data['program_change_reason'] ?? ''), $actor);
            }

            if ($ownerChanged) {
                $this->grantOwnerAccess($application, $actor);
            }

            $this->audit->log(
                action: AuditAction::GrantApplicationUpdated,
                subject: $application,
                meta: ['code' => $application->code],
                actor: $actor,
                clientId: $application->client_id,
            );

            return $application->fresh() ?? $application;
        });

        // Cambiato il responsabile: il nuovo prende il suo filo di avvisi, il
        // vecchio lo perde se non gli resta nulla da seguire. Fuori dalla
        // transazione, come le altre notifiche.
        if ($ownerChanged) {
            $this->assignmentAlerts->sync($updated, $updated->owner, $actor);

            if ($previousOwnerId !== null && (int) $previousOwnerId !== (int) $updated->owner_user_id) {
                $this->assignmentAlerts->sync($updated, User::query()->find($previousOwnerId), $actor);
            }
        }

        return $updated;
    }

    /**
     * Fa avanzare la pratica, se le precondizioni sono soddisfatte.
     *
     * @param  array<string, mixed>  $grant  data e importi della concessione, scritti nel passaggio ad «Ammessa»
     * @param  bool  $email  l'avviso al cliente entra anche nel riepilogo email
     * @param  string|null  $clientText  il testo dell'avviso, se chi conferma lo ha cambiato
     *
     * @throws RuntimeException con i motivi, quando la transizione è bloccata
     */
    public function transition(
        GrantApplication $application,
        GrantApplicationStatus $to,
        User $actor,
        ?string $note = null,
        array $grant = [],
        bool $email = true,
        ?string $clientText = null,
    ): GrantApplication {
        // In memoria: si salvano solo se il passaggio riesce.
        if ($to === GrantApplicationStatus::Ammessa) {
            $application->fill(array_filter(
                array_intersect_key($grant, array_flip(['granted_at', 'granted_aid_amount', 'admitted_investment_amount'])),
                fn (mixed $value): bool => filled($value)
            ));
        }

        $blockers = $this->stateMachine->blockers($application, $to);

        if ($blockers !== []) {
            throw new RuntimeException(implode(' ', $blockers));
        }

        $updated = DB::transaction(function () use ($application, $to, $actor, $note): GrantApplication {
            $from = $application->status;

            // Chi conferma lo ha letto: qui resta scritto che cosa mancava.
            $missing = $this->stateMachine->missingBefore($application, $to);

            if ($missing !== []) {
                $note = trim($note."\nConfermato anche se mancava: ".implode(' ', $missing));
            }

            // Prima del cambio: le fasi di una vecchia pratica dipendono dallo stato.
            $this->phases->materialize($application);

            $application->status = $to;
            $application->updated_by = $actor->id;

            // Le date che l'operatore si dimenticherebbe di compilare le
            // riempie il passaggio di stato, se sono ancora vuote: una data
            // dedotta dal passaggio è meglio di nessuna data, e resta
            // modificabile.
            $this->stampDate($application, $to);

            $application->save();

            $this->recordStatusChange($application, $from, $to, $actor, $note);

            if ($to === GrantApplicationStatus::Ammessa) {
                $this->phases->openAfterGrant($application, $actor);
            } elseif ($to === GrantApplicationStatus::SalInCorso) {
                $this->phases->openForInterimReport($application, $actor);
            }

            // Entrando in una fase nuova, i documenti di quella fase vanno
            // chiesti: se l'elenco arrivasse solo alla creazione, i documenti
            // di SAL e rendicontazione non comparirebbero mai.
            $this->syncRequiredDocuments($application, $actor);

            $this->audit->log(
                action: AuditAction::GrantApplicationStatusChanged,
                subject: $application,
                meta: [
                    'from' => $from->value,
                    'to' => $to->value,
                    'note' => $note,
                ],
                actor: $actor,
                clientId: $application->client_id,
            );

            return $application->fresh() ?? $application;
        });

        /*
         * La notifica al cliente sta FUORI dalla transazione.
         *
         * Dentro, un errore nel salvare la notifica annullerebbe il
         * passaggio di stato: la pratica è avanzata davvero, e il fatto
         * che la campanella del cliente non si sia accesa non può
         * disfarlo. Il notifier non solleva, ma non deve nemmeno poterlo.
         */
        $this->notifier->applicationStatusChanged($updated, $email, $clientText);
        $this->syncPhaseAlerts($updated);

        // Stato terminale (chiusa, archiviata, rinunciata, non ammessa): non
        // c'è più lavoro da seguire, i fili di avvisi si chiudono con lei.
        if ($updated->status->isTerminal()) {
            $this->assignmentAlerts->closeAll($updated);
        }

        /*
         * Il registro degli aiuti si allinea allo stato.
         *
         * E' il buco che questa riga chiude: il plafond de minimis esisteva,
         * ma il registro si riempiva a mano, quindi una pratica concessa dalla
         * piattaforma non consumava la capienza. Chi guardava la scheda vedeva
         * capienza che non c'era, e l'errore emergeva dal diniego.
         *
         * Fuori dalla transazione, come la notifica: la pratica e' avanzata
         * davvero, e un problema nello scrivere il registro non puo' disfarlo.
         * Lo stato e il registro si riallineano alla transizione successiva, o
         * con `fianca:sync-state-aids`.
         */
        $this->aidLedger->syncFromApplication($updated, $actor);

        /*
         * Il compenso di successo matura alla concessione.
         *
         * Si registra, non si fattura: l'emissione sta nell'hub. Ma l'importo
         * si congela adesso, con le condizioni del mandato che copre questa
         * pratica - ricalcolarlo mesi dopo su un listino cambiato darebbe un
         * numero diverso, e nessuno saprebbe quale dei due e' quello giusto.
         *
         * Senza mandato non matura niente: non c'e' una percentuale
         * concordata, e inventarne una sarebbe peggio che non avere il dato.
         */
        if ($updated->status->isGranted()) {
            $mandato = $this->mandates->coveringMandate($updated);

            if ($mandato !== null) {
                $this->billing->onApplicationGranted($updated, $mandato, $actor);
            }
        }

        /*
         * Notion, se il cliente ha la sincronizzazione attiva.
         *
         * `queueFor()` verifica da se' che l'integrazione sia attiva: senza,
         * ogni punto di chiamata dovrebbe ricordarselo, e una coda piena di
         * job che non fanno niente nasconde quelli veri.
         */
        SyncToNotion::queueFor(NotionSyncLink::TARGET_APPLICATIONS, $updated->id);

        return $updated;
    }

    /**
     * Apre una fase dei documenti su questa pratica soltanto.
     *
     * @throws RuntimeException se quella fase non si può aprire adesso
     */
    public function openPhase(GrantApplication $application, GrantPhase $phase, User $actor): GrantApplicationPhase
    {
        $opened = DB::transaction(function () use ($application, $phase, $actor): GrantApplicationPhase {
            // Due clic insieme non devono aprire due SAL.
            GrantApplication::query()->whereKey($application->id)->lockForUpdate()->first();

            $row = $this->phases->openByOperator($application, $phase, $actor);
            // Chi apre una fase ne vuole l'elenco, anche su una pratica già erogata.
            $this->syncRequiredDocuments($application, $actor, [$row->phase->key($row->number)]);

            return $row;
        });

        $this->syncPhaseAlerts($application);

        return $opened;
    }

    private function syncPhaseAlerts(GrantApplication $application): void
    {
        $program = $application->program()->first();

        if ($program !== null) {
            $this->alerts->syncProgramPhases($program);
        }
    }

    /**
     * Che cosa succede ai requisiti documentali passando a un altro bando.
     *
     * Un requisito è lo stesso se chiede lo stesso tipo di documento nella
     * stessa fase: la riga resta, con il file, e cambia solo il requisito a cui
     * punta. Le righe aggiunte a mano (senza requisito) non si toccano.
     *
     * @return array{
     *     kept: Collection<int, array{document: GrantApplicationDocument, requirement: GrantDocumentRequirement}>,
     *     released: Collection<int, GrantApplicationDocument>,
     *     removed: Collection<int, GrantApplicationDocument>,
     *     added: Collection<int, GrantDocumentRequirement>
     * }
     */
    public function programChangePlan(GrantApplication $application, GrantProgram $program): array
    {
        $investimento = $this->plannedInvestment($application);
        $chiave = fn (GrantDocumentRequirement|GrantApplicationDocument $riga): string => $riga->document_type_id.'|'.$riga->phase->current()->value;

        $nuovi = $program->documentRequirements()->where('is_active', true)->with('documentType')->get()->keyBy($chiave);
        $aperte = $this->phases->open($application)->map(fn (array $p): string => $p['phase']->value);
        $righe = $application->documents()->whereNotNull('grant_document_requirement_id')
            ->with(['documentType', 'requirement'])->get();

        $kept = collect();
        $released = collect();
        $removed = collect();

        foreach ($righe as $riga) {
            $requisito = $nuovi->get($chiave($riga));

            if ($requisito !== null) {
                $kept->push(['document' => $riga, 'requirement' => $requisito]);
            } elseif ($riga->client_document_id !== null || filled($riga->google_drive_file_id) || filled($riga->google_drive_file_url)) {
                $released->push($riga);
            } else {
                $removed->push($riga);
            }
        }

        $presenti = $kept->map(fn (array $k): string => $chiave($k['document']))
            ->merge($application->documents()->whereNull('grant_document_requirement_id')->get()
                ->reject(fn (GrantApplicationDocument $d): bool => $d->not_required_cause === GrantApplicationDocument::CAUSE_PROGRAM)
                ->map($chiave))
            ->all();

        $added = $nuovi->reject(fn (GrantDocumentRequirement $r): bool => in_array($chiave($r), $presenti, true)
            // Una fase ancora chiusa si popolerà quando si apre.
            || ! $aperte->contains($r->phase->current()->value)
            || ($r->min_investment_amount !== null && $investimento !== null && $investimento < (float) $r->min_investment_amount)
        )->values();

        return compact('kept', 'released', 'removed', 'added');
    }

    /**
     * Applica il cambio di bando già salvato sulla pratica.
     *
     * Nessun file si perde: i documenti presenti che il nuovo bando non chiede
     * restano sulla pratica come facoltativi. Si tolgono solo le righe vuote.
     */
    private function changeProgram(GrantApplication $application, ?GrantProgram $previous, string $reason, User $actor): void
    {
        $program = $application->program;

        if ($program === null) {
            return;
        }

        $piano = $this->programChangePlan($application, $program);

        foreach ($piano['kept'] as $k) {
            $k['document']->update([
                'grant_document_requirement_id' => $k['requirement']->id,
                'client_instructions' => null,
                'is_mandatory' => $k['requirement']->is_mandatory,
                'sort_order' => $k['requirement']->sort_order,
            ] + ($k['document']->not_required_cause === GrantApplicationDocument::CAUSE_PROGRAM ? GrantApplicationDocument::REQUIRED : []));
        }

        foreach ($piano['released'] as $riga) {
            $riga->update(['is_mandatory' => false]);
        }

        foreach ($piano['removed'] as $riga) {
            $riga->delete();
        }

        $this->syncRequiredDocuments($application, $actor, true);

        $this->audit->log(
            action: AuditAction::GrantApplicationProgramChanged,
            subject: $application,
            meta: [
                'code' => $application->code,
                'from' => $previous?->name,
                'from_id' => $previous?->id,
                'to' => $program->name,
                'to_id' => $program->id,
                'reason' => $reason,
                'requirements_removed' => $piano['removed']->count(),
                'files_kept' => $piano['kept']->filter(fn (array $k): bool => $k['document']->client_document_id !== null)->count()
                    + $piano['released']->count(),
            ],
            actor: $actor,
            clientId: $application->client_id,
        );
    }

    /**
     * Ultima difesa, per le strade che non passano dal form.
     */
    private function assertProgramOfSameTenant(GrantApplication $application): void
    {
        $studio = Client::query()->withoutGlobalScopes()->whereKey($application->client_id)->value('tenant_id');
        $catalogo = GrantProgram::withoutTenancy()->whereKey($application->grant_program_id)->value('tenant_id');

        if ($studio !== null && $catalogo !== null && $studio !== $catalogo) {
            throw new RuntimeException('Il bando è nel catalogo di un altro studio.');
        }
    }

    /**
     * Porta sulla pratica i documenti del bando che ancora non ha.
     *
     * Serve quando la pratica nasce o apre una fase; i cambiamenti successivi
     * del bando li porta `DocumentInheritance`. Solo per le fasi aperte e non
     * ancora presentate. L'elenco dei SAL è uno nel bando e si ripete per ogni
     * SAL aperto, con righe e file separati.
     *
     * Idempotente: aggiunge e basta. Un documento segnato «Non richiesto per
     * questo cliente» resta com'è.
     *
     * @param  array<int, string>|true  $evenPresented  le fasi da riempire anche se già presentate; true = tutte
     * @return int numero di righe create
     */
    public function syncRequiredDocuments(GrantApplication $application, ?User $actor = null, array|true $evenPresented = []): int
    {
        $program = $application->program;

        if ($program === null) {
            return 0;
        }

        $requirements = $program->documentRequirements()
            ->where('is_active', true)
            ->with('documentType')
            ->get();

        $open = $this->phases->open($application);

        $rows = $application->documents()->get()->toBase();
        $created = 0;

        $investimento = $this->plannedInvestment($application);

        // Un requisito per ogni volta che la sua fase è aperta.
        $due = $requirements->flatMap(fn (GrantDocumentRequirement $r): array => $open
            ->filter(fn (array $p): bool => $p['phase'] === $r->phase->current())
            ->map(fn (array $p): array => [$r, $p['number']])
            ->values()
            ->all());

        foreach ($due as [$requirement, $number]) {
            $row = $this->rowFor($rows, $requirement, $number);

            if ($row !== null && $row->not_required_cause !== GrantApplicationDocument::CAUSE_PROGRAM) {
                continue;
            }

            if ($evenPresented !== true
                && ! in_array($requirement->phase->key($number), $evenPresented, true)
                && $this->phases->frozenReason($application, $requirement->phase, $number) !== null) {
                continue;
            }

            if ($this->isBelowThreshold($requirement, $investimento)) {
                continue;
            }

            $this->inherit($application, $requirement, $number, $actor, $row);
            $created++;
        }

        return $created;
    }

    /**
     * La riga della pratica che risponde a un requisito del bando.
     *
     * Prima quella collegata, poi una dello stesso tipo nella stessa fase: un
     * requisito tolto e rimesso cambia id, ma è lo stesso documento.
     *
     * @param  Collection<int, GrantApplicationDocument>  $rows
     */
    public function rowFor(Collection $rows, GrantDocumentRequirement $requirement, int $number): ?GrantApplicationDocument
    {
        $phase = $requirement->phase->current();

        return $rows->first(fn (GrantApplicationDocument $d): bool => $d->grant_document_requirement_id === $requirement->id
                && ($phase !== GrantPhase::InterimReport || $d->phase_number === $number))
            ?? $rows
                ->filter(fn (GrantApplicationDocument $d): bool => $d->document_type_id === $requirement->document_type_id
                    && $d->phase->current() === $phase && $d->phase_number === $number)
                ->sortBy(fn (GrantApplicationDocument $d): int => $d->not_required_cause === GrantApplicationDocument::CAUSE_PROGRAM ? 1 : 0)
                ->first();
    }

    /**
     * Il requisito con una soglia d'investimento non si chiede sotto la soglia.
     *
     * Se l'investimento NON È NOTO si chiede lo stesso: il verso prudente è
     * chiedere un documento che forse non serve, non presentare una domanda
     * senza un documento che serviva. Se domani il piano scende sotto la
     * soglia la riga resta: la toglie una persona, guardandola.
     */
    public function isBelowThreshold(GrantDocumentRequirement $requirement, ?float $investment): bool
    {
        return $requirement->min_investment_amount !== null
            && $investment !== null
            && $investment < (float) $requirement->min_investment_amount;
    }

    /**
     * Scrive sulla pratica un documento chiesto dal bando.
     *
     * @param  GrantApplicationDocument|null  $row  la riga che il bando aveva tolto: torna con il suo file
     */
    public function inherit(
        GrantApplication $application,
        GrantDocumentRequirement $requirement,
        int $number,
        ?User $actor,
        ?GrantApplicationDocument $row = null,
    ): GrantApplicationDocument {
        $values = [
            'origin' => GrantApplicationDocument::ORIGIN_PROGRAM,
            'grant_document_requirement_id' => $requirement->id,
            'client_instructions' => null,
            'is_mandatory' => $requirement->is_mandatory,
            'sort_order' => $requirement->sort_order,
        ];

        if ($row !== null) {
            $row->update($values + GrantApplicationDocument::REQUIRED);
        } else {
            $row = $application->documents()->create($values + [
                'document_type_id' => $requirement->document_type_id,
                'phase' => $requirement->phase->value,
                'phase_number' => $number,
                'status' => GrantApplicationDocument::STATUS_MISSING,
                'title' => $requirement->documentType?->name,
                'note' => $this->thresholdNote($requirement, $this->plannedInvestment($application)),
            ]);
        }

        // Documento aziendale: se in archivio ce n'è uno valido, si
        // collega subito e il cliente non se lo vede chiedere.
        if (! $row->hasFile() && $requirement->isReusableFromArchive()) {
            $this->linkFromArchive($row, $actor);
        }

        return $row;
    }

    /**
     * Sopra la soglia si dice perché il documento è chiesto.
     */
    private function thresholdNote(GrantDocumentRequirement $requirement, ?float $investment): ?string
    {
        if ($requirement->min_investment_amount === null) {
            return null;
        }

        $threshold = number_format((float) $requirement->min_investment_amount, 0, ',', '.');

        return $investment === null
            ? sprintf(
                'Richiesto in via prudenziale: l\'investimento previsto non è ancora noto, e '
                .'il bando lo chiede sopra i %s €.',
                $threshold
            )
            : sprintf(
                'Richiesto perché l\'investimento previsto (%s €) raggiunge la soglia di %s € '
                .'indicata per questo bando.',
                number_format($investment, 0, ',', '.'),
                $threshold
            );
    }

    /**
     * L'investimento previsto, per le soglie dei requisiti.
     *
     * Il piano confermato vince sull'importo indicato all'apertura: è il dato
     * più recente e quello che va all'ente. Senza nessuno dei due, `null` —
     * non zero: zero farebbe risultare «sotto soglia» una pratica di cui non
     * si sa ancora niente.
     */
    public function plannedInvestment(GrantApplication $application): ?float
    {
        $versione = $application->planVersions()
            ->where('is_current', true)
            ->where('is_draft', false)
            ->with('items')
            ->first();

        if ($versione !== null && $versione->items->isNotEmpty()) {
            return round((float) $versione->items->sum('planned_amount'), 2);
        }

        return $application->planned_investment_amount === null
            ? null
            : (float) $application->planned_investment_amount;
    }

    /**
     * Cerca in archivio un documento valido del tipo richiesto e lo collega.
     *
     * Collega SOLO documenti verificati e non scaduti: collegare un documento
     * da verificare farebbe risultare soddisfatto un requisito su cui nessuno
     * ha ancora guardato.
     */
    public function linkFromArchive(GrantApplicationDocument $document, ?User $actor = null): bool
    {
        $typeId = $document->document_type_id
            ?? $document->requirement?->document_type_id;

        if ($typeId === null) {
            return false;
        }

        $application = $document->application;

        if ($application === null) {
            return false;
        }

        /*
         * Il controllo sta anche qui, e non solo sul requisito.
         *
         * `linkFromArchive()` è pubblico e viene chiamato anche a mano
         * dall'operatore: se il rifiuto stesse solo in
         * `isReusableFromArchive()`, il collegamento manuale di una
         * dichiarazione de minimis di un'altra domanda passerebbe. Due
         * controlli per la stessa regola, perché le porte sono due.
         */
        $tipo = DocumentType::query()->find($typeId);

        if ($tipo?->isPerApplication() === true) {
            return false;
        }

        $candidate = ClientDocument::query()
            ->where('client_id', $application->client_id)
            ->where('document_type_id', $typeId)
            ->usable()
            // Se il bando lo vuole recente, un file senza data non basta.
            ->when($document->maxAgeDays() !== null, fn ($query) => $query
                ->whereDate('document_date', '>=', Carbon::today()->subDays((int) $document->maxAgeDays())))
            ->orderByDesc('document_date')
            ->orderByDesc('id')
            ->first();

        if ($candidate === null) {
            return false;
        }

        $document->attach($candidate, $actor);

        return true;
    }

    /**
     * Rivaluta lo stato dei documenti collegati.
     *
     * Un documento scade nel tempo senza che nessuno tocchi la pratica: senza
     * questo controllo una visura scaduta continuerebbe a far sembrare
     * completo un requisito.
     *
     * @return int numero di righe aggiornate
     */
    public function refreshDocumentStatuses(GrantApplication $application): int
    {
        $updated = 0;

        $documents = $application->documents()->with(['clientDocument', 'requirement'])->get();

        foreach ($documents as $document) {
            $status = $document->statusFor($document->clientDocument);

            // Scaduto dopo essere stato presentato: quando è servito era valido.
            if ($status === GrantApplicationDocument::STATUS_EXPIRED
                && $document->status === GrantApplicationDocument::STATUS_VERIFIED
                && $this->phases->frozenReason($application, $document->phase, $document->phase_number) !== null) {
                continue;
            }

            if ($document->status !== $status) {
                $document->update(['status' => $status]);
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * Converte un'opportunità accettata in una pratica.
     *
     * Esiste come metodo e non come codice nel controller perché la
     * conversione dovrà avvenire anche da un'azione del cliente nell'Area
     * Cliente, e le due strade devono produrre la stessa pratica.
     *
     * @param  array<string, mixed>  $extra
     */
    public function createFromProgram(
        int $clientId,
        GrantProgram $program,
        User $actor,
        array $extra = [],
    ): GrantApplication {
        return $this->create(array_merge([
            'client_id' => $clientId,
            'grant_program_id' => $program->id,
            'owner_user_id' => $actor->id,
        ], $extra), $actor);
    }

    /**
     * Il responsabile di una pratica deve vederla.
     *
     * Come per le lavorazioni: un operatore vede solo i clienti assegnati, e
     * nominarlo responsabile senza dargli il cliente lo lascerebbe con una
     * pratica che non può aprire. L'helper non fa nulla per i ruoli che
     * vedono già tutto, né fra studi diversi.
     */
    private function grantOwnerAccess(GrantApplication $application, User $actor): void
    {
        if ($application->owner_user_id === null) {
            return;
        }

        $owner = $application->owner;
        $client = $application->client;

        if ($owner !== null && $client !== null) {
            $this->lastOwnerAccessGranted = $this->provisioning->grantClientAccess($owner, $client, $actor);
        }
    }

    private function recordStatusChange(
        GrantApplication $application,
        ?GrantApplicationStatus $from,
        GrantApplicationStatus $to,
        ?User $actor,
        ?string $note,
    ): void {
        $application->statusHistory()->create([
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'user_id' => $actor?->id,
            'note' => $note,
            'changed_at' => Carbon::now(),
        ]);
    }

    /**
     * Riempie la data corrispondente allo stato, se è ancora vuota.
     */
    private function stampDate(GrantApplication $application, GrantApplicationStatus $to): void
    {
        $field = match ($to) {
            GrantApplicationStatus::Presentata => 'submitted_at',
            GrantApplicationStatus::Ammessa => 'granted_at',
            GrantApplicationStatus::InRealizzazione => 'investment_start_date',
            default => null,
        };

        if ($field !== null && $application->{$field} === null) {
            $application->{$field} = Carbon::today();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $keys = [
            'client_id',
            'grant_program_id',
            'project_id',
            'code',
            'cup',
            'cig',
            'requires_cup_in_invoice',
            'requires_cup_in_payment_reason',
            'requires_cig',
            'protocol_number',
            'owner_user_id',
            'requested_at',
            'submitted_at',
            'granted_at',
            'investment_start_date',
            'investment_end_date',
            'interim_report_due_date',
            'final_reporting_due_date',
            'planned_investment_amount',
            'admitted_investment_amount',
            'requested_aid_amount',
            'granted_aid_amount',
            'disbursed_aid_amount',
            'internal_notes',
        ];

        $attributes = [];

        foreach ($keys as $key) {
            if (array_key_exists($key, $data)) {
                $attributes[$key] = $data[$key] === '' ? null : $data[$key];
            }
        }

        return $attributes;
    }

    /**
     * Requisiti del bando per cui la pratica non ha ancora una riga.
     *
     * @return array<int, GrantDocumentRequirement>
     */
    public function pendingRequirements(GrantApplication $application): array
    {
        $program = $application->program;

        if ($program === null) {
            return [];
        }

        $linked = $application->documents()
            ->whereNotNull('grant_document_requirement_id')
            ->pluck('grant_document_requirement_id')
            ->all();

        return $program->documentRequirements()
            ->where('is_active', true)
            ->whereNotIn('id', $linked)
            ->get()
            ->all();
    }
}
