<?php

namespace App\Services\Grants;

use App\Enums\OnboardingStatus;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientOnboarding;
use App\Models\ClientOnboardingDocument;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\Calendar\GoogleCalendarService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Percorso di avvio di un nuovo cliente.
 *
 * Due scelte che riguardano come il cliente vive questo tratto.
 *
 * **L'appuntamento ha due date.** Il cliente propone, lo studio conferma. Con
 * un solo campo una proposta sembrerebbe un appuntamento preso, e qualcuno non
 * si presenterebbe.
 *
 * **I documenti base si collegano dall'archivio se ci sono già.** Un cliente
 * che ha già caricato la visura per un'altra ragione non se la deve vedere
 * chiedere di nuovo al primo incontro.
 *
 * L'evento su Google Calendar si crea alla **conferma** dell'appuntamento, non
 * alla proposta: una proposta del cliente che finisce sul calendario farebbe
 * comparire impegni che nessuno ha accettato.
 *
 * Non propaga errori: l'appuntamento confermato resta confermato anche se
 * l'evento non si crea. Il dato vero e' a database, il calendario e' una
 * comodita' — vedi `docs/INTEGRAZIONE_CALENDAR.md`.
 */
class OnboardingService
{
    public function __construct(private readonly GoogleCalendarService $calendar) {}

    /**
     * Avvia il percorso per un'azienda.
     *
     * Idempotente: se l'onboarding esiste già lo restituisce invece di
     * crearne un secondo. Due percorsi sulla stessa azienda renderebbero
     * ambiguo lo stato mostrato al cliente.
     */
    public function start(Client $client, User $actor, ?string $clientNotes = null): ClientOnboarding
    {
        $existing = ClientOnboarding::query()->where('client_id', $client->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($client, $actor, $clientNotes): ClientOnboarding {
            $onboarding = ClientOnboarding::query()->create([
                'tenant_id' => $client->tenant_id ?? 'default',
                'client_id' => $client->id,
                'status' => OnboardingStatus::Richiesta,
                'requested_at' => Carbon::today(),
                'owner_user_id' => $actor->id,
                'client_notes' => $clientNotes,
                'created_by' => $actor->id,
            ]);

            $this->seedBaseDocuments($onboarding);

            return $onboarding->fresh() ?? $onboarding;
        });
    }

    /**
     * Prepara la checklist dei documenti base.
     *
     * Prende i tipi marcati `is_base_document` nel catalogo: sono quelli che
     * servono per capire a quali bandi l'azienda può accedere, prima di sapere
     * su quale si lavorerà.
     *
     * @return int numero di righe create
     */
    public function seedBaseDocuments(ClientOnboarding $onboarding): int
    {
        $types = DocumentType::query()
            ->active()
            ->base()
            // Un tipo aggiunto per un bando non diventa un documento che si
            // chiede a ogni nuovo cliente.
            ->where('tenant_id', DocumentType::PLATFORM)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $existing = $onboarding->documents()->pluck('document_type_id')->all();
        $created = 0;

        foreach ($types as $index => $type) {
            if (in_array((int) $type->id, array_map('intval', $existing), true)) {
                continue;
            }

            $document = $onboarding->documents()->create([
                'document_type_id' => $type->id,
                'is_mandatory' => true,
                'status' => ClientOnboardingDocument::STATUS_MISSING,
                'client_instructions' => $type->description,
                'sort_order' => $index,
            ]);

            $created++;

            // Se il documento è già in archivio e valido, si collega: un
            // cliente che l'ha caricato per un'altra ragione non se lo deve
            // vedere chiedere di nuovo.
            $this->linkFromArchive($document);
        }

        return $created;
    }

    /**
     * Collega un documento già presente in archivio, se utilizzabile.
     */
    public function linkFromArchive(ClientOnboardingDocument $document): bool
    {
        $onboarding = $document->onboarding;

        if ($onboarding === null) {
            return false;
        }

        $candidate = ClientDocument::query()
            ->where('client_id', $onboarding->client_id)
            ->where('document_type_id', $document->document_type_id)
            ->usable()
            ->orderByDesc('document_date')
            ->orderByDesc('id')
            ->first();

        if ($candidate === null) {
            return false;
        }

        $document->update([
            'client_document_id' => $candidate->id,
            'status' => ClientOnboardingDocument::STATUS_VERIFIED,
        ]);

        return true;
    }

    /**
     * Rivaluta lo stato dei documenti della checklist.
     *
     * Serve dopo che lo staff ha verificato o rifiutato un documento: senza,
     * la checklist resterebbe indietro rispetto all'archivio.
     *
     * @return int righe aggiornate
     */
    public function refreshDocuments(ClientOnboarding $onboarding): int
    {
        $updated = 0;

        foreach ($onboarding->documents()->with('clientDocument')->get() as $document) {
            // Un documento non ancora collegato si prova a collegare: può
            // essere arrivato in archivio dopo la creazione della checklist.
            if ($document->client_document_id === null) {
                if ($this->linkFromArchive($document)) {
                    $updated++;
                }

                continue;
            }

            $linked = $document->clientDocument;

            $status = match (true) {
                $linked === null => ClientOnboardingDocument::STATUS_MISSING,
                $linked->isUsable() => ClientOnboardingDocument::STATUS_VERIFIED,
                default => ClientOnboardingDocument::STATUS_PROVIDED,
            };

            if ($document->status !== $status) {
                $document->update(['status' => $status]);
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * Il cliente propone una data.
     *
     * NON fissa l'appuntamento: lo stato diventa «da confermare», e la data
     * vera resta vuota finché lo studio non risponde.
     */
    public function proposeAppointment(
        ClientOnboarding $onboarding,
        Carbon $proposedAt,
        ?string $note = null,
    ): ClientOnboarding {
        if ($proposedAt->isPast()) {
            throw new RuntimeException('La data proposta è già passata.');
        }

        $onboarding->update([
            'appointment_proposed_at' => $proposedAt,
            'appointment_proposal_note' => $note,
            // La data confermata si azzera: una nuova proposta rimette in
            // discussione quella precedente.
            'appointment_at' => null,
            'appointment_confirmed_by' => null,
            'status' => OnboardingStatus::AppuntamentoDaConfermare,
        ]);

        return $onboarding->refresh();
    }

    /**
     * Lo studio conferma l'appuntamento.
     *
     * Può confermare la data proposta o una diversa: capita, e il cliente
     * vede quella confermata.
     */
    public function confirmAppointment(
        ClientOnboarding $onboarding,
        User $actor,
        ?Carbon $confirmedAt = null,
    ): ClientOnboarding {
        $date = $confirmedAt ?? $onboarding->appointment_proposed_at;

        if ($date === null) {
            throw new RuntimeException(
                'Non c\'è una data da confermare: indicala, oppure attendi la proposta del cliente.'
            );
        }

        $onboarding->update([
            'appointment_at' => $date,
            'appointment_confirmed_by' => $actor->id,
            'status' => OnboardingStatus::AppuntamentoFissato,
        ]);

        /*
         * L'evento sul calendario, DOPO il salvataggio e senza propagare
         * errori.
         *
         * L'appuntamento confermato resta confermato anche se l'evento non si
         * crea: il dato vero e' a database, il calendario e' una comodita'.
         * Far fallire la conferma perche' Google non risponde significherebbe
         * perdere la cosa che conta per la cosa che aiuta.
         *
         * In sincrono e non in coda: chi conferma un appuntamento guarda il
         * calendario subito dopo, e un evento che compare un minuto piu'
         * tardi fa ricontrollare.
         */
        $eventId = $this->calendar->upsertOnboardingEvent($onboarding->refresh());

        if ($eventId !== null && $eventId !== $onboarding->google_calendar_event_id) {
            $onboarding->update(['google_calendar_event_id' => $eventId]);
        }

        return $onboarding->refresh();
    }

    /**
     * Fa avanzare il percorso.
     *
     * NON è una state machine rigida: l'onboarding è un percorso commerciale
     * e capita di saltare passaggi — un cliente che arriva con i documenti
     * già pronti non ha bisogno di una fase di raccolta. Si controlla solo che
     * la fase di analisi non si chiuda con documenti obbligatori mancanti,
     * perché da lì in poi nessuno li chiederebbe più.
     */
    public function advance(
        ClientOnboarding $onboarding,
        OnboardingStatus $target,
        User $actor,
        ?string $note = null,
    ): ClientOnboarding {
        if (
            $onboarding->status === OnboardingStatus::AnalisiIniziale
            && $target !== OnboardingStatus::AnalisiIniziale
        ) {
            $this->refreshDocuments($onboarding);

            $missing = $onboarding->fresh()?->loadMissing('documents.documentType')
                ->missingMandatoryDocuments() ?? [];

            if ($missing !== []) {
                throw new RuntimeException(sprintf(
                    'Mancano documenti base: %s. Da qui in poi nessuno li chiederebbe più.',
                    implode(', ', $missing)
                ));
            }
        }

        $onboarding->update([
            'status' => $target,
            'notes' => $note ?? $onboarding->notes,
            'completed_at' => $target->isComplete() ? Carbon::now() : null,
        ]);

        return $onboarding->refresh();
    }

    /**
     * Quadro dell'onboarding, per staff e cliente.
     *
     * @return array<string, mixed>
     */
    public function summary(ClientOnboarding $onboarding): array
    {
        $onboarding->loadMissing(['documents.documentType', 'documents.clientDocument', 'owner']);

        return [
            'status' => $onboarding->status->value,
            'status_label' => $onboarding->status->label(),
            'client_status_label' => $onboarding->status->clientLabel(),
            'client_status_description' => $onboarding->status->clientDescription(),
            'suggested_next' => $onboarding->status->suggestedNext()?->value,
            'suggested_next_label' => $onboarding->status->suggestedNext()?->label(),
            'step' => $onboarding->status->step(),
            'total_steps' => OnboardingStatus::totalSteps(),
            'progress_percent' => $onboarding->progressPercent(),

            'requested_at' => $onboarding->requested_at?->toDateString(),
            'appointment_proposed_at' => $onboarding->appointment_proposed_at?->toDateTimeString(),
            'appointment_proposal_note' => $onboarding->appointment_proposal_note,
            'appointment_at' => $onboarding->appointment_at?->toDateTimeString(),
            'has_pending_proposal' => $onboarding->hasPendingProposal(),
            'has_confirmed_appointment' => $onboarding->hasConfirmedAppointment(),

            'owner_name' => $onboarding->owner?->name,
            'client_notes' => $onboarding->client_notes,

            'documents' => $onboarding->documents->map(
                fn (ClientOnboardingDocument $document): array => [
                    'id' => $document->id,
                    'title' => $document->displayTitle(),
                    'is_mandatory' => $document->is_mandatory,
                    'status' => $document->status,
                    'client_status_label' => $document->clientStatusLabel(),
                    'client_instructions' => $document->client_instructions,
                    'is_satisfied' => $document->isSatisfied(),
                ]
            )->values()->all(),

            'missing_mandatory' => $onboarding->missingMandatoryDocuments(),
        ];
    }
}
