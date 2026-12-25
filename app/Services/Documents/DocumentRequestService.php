<?php

namespace App\Services\Documents;

use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentRequest;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Chi ha chiesto cosa, quando, con quale scadenza, e com'è finita.
 *
 * L'obiettivo è una frase sola: **nessun «non mi avete chiesto quel
 * documento»**. Oggi la richiesta vive in una telefonata o in una mail, e
 * quando l'ente chiude una pratica per carenza documentale nessuno riesce più
 * a ricostruire cosa era stato chiesto e quante volte.
 *
 * Le tre scelte che reggono tutto
 * -------------------------------
 * **Si chiude da sola.** Quando arriva un documento del tipo richiesto la
 * richiesta passa a «ricevuta» senza che nessuno ci clicchi sopra. Una
 * richiesta che si chiude a mano resta aperta per sempre, e dopo un mese il
 * registro mostra arretrati che non esistono — il modo più rapido per smettere
 * di guardarlo.
 *
 * **Non si duplica.** Richiedere due volte lo stesso documento aggiorna la
 * richiesta aperta invece di affiancarne una seconda: due righe identiche nel
 * registro fanno sembrare che il cliente sia stato sollecitato quando invece è
 * stato solo riscritto lo stesso rigo.
 *
 * **I solleciti si contano.** È la differenza fra «ve l'avevamo chiesto» e
 * «ve l'abbiamo chiesto il 3 marzo, risollecitato il 18 e il 29». La seconda
 * frase chiude la discussione.
 */
class DocumentRequestService
{
    /** Giorni di default fra la richiesta e la scadenza. */
    public const DEFAULT_DUE_DAYS = 15;

    /** Giorni minimi fra un sollecito e il successivo. */
    public const REMINDER_INTERVAL_DAYS = 7;

    // ------------------------------------------------------------------
    // Creazione
    // ------------------------------------------------------------------

    /**
     * Registra una richiesta, o aggiorna quella già aperta.
     *
     * @param  array<string, mixed>  $data
     */
    public function request(Client $client, array $data, ?User $actor = null): DocumentRequest
    {
        $documentType = $this->resolveType($data['document_type_id'] ?? null);
        $applicationId = $data['grant_application_id'] ?? null;

        $titolo = trim((string) ($data['title'] ?? '')) !== ''
            ? trim((string) $data['title'])
            : ($documentType->name ?? 'Documento richiesto');

        $scadenza = $this->toDate($data['due_at'] ?? null)
            ?? Carbon::today()->addDays(self::DEFAULT_DUE_DAYS);

        return DB::transaction(function () use (
            $client, $data, $actor, $documentType, $applicationId, $titolo, $scadenza
        ): DocumentRequest {
            $aperta = $this->findPending($client, $documentType?->id, $applicationId, $titolo);

            if ($aperta !== null) {
                /*
                 * Si aggiorna, non si duplica.
                 *
                 * La scadenza si sposta solo in avanti: riallinearla a una
                 * data più vicina trasformerebbe in ritardo una richiesta che
                 * non lo è, e il ritardo è il dato su cui si solleciterà.
                 */
                $aperta->update([
                    'title' => $titolo,
                    'instructions' => $data['instructions'] ?? $aperta->instructions,
                    'due_at' => $aperta->due_at === null || $scadenza->gt($aperta->due_at)
                        ? $scadenza
                        : $aperta->due_at,
                ]);

                return $aperta->refresh();
            }

            return DocumentRequest::query()->create([
                'tenant_id' => $client->tenant_id ?? 'default',
                'client_id' => $client->id,
                'grant_application_id' => $applicationId,
                'document_type_id' => $documentType?->id,
                'title' => $titolo,
                'instructions' => $data['instructions'] ?? $documentType?->description,
                'status' => DocumentRequest::STATUS_PENDING,
                'due_at' => $scadenza,
                'requested_by' => $actor?->id,
                'requested_at' => Carbon::now(),
            ]);
        });
    }

    /**
     * Chiede i documenti obbligatori che mancano a una pratica.
     *
     * Legge l'elenco della pratica, con le sue eccezioni, e l'archivio: chiede
     * solo quello che non c'è. Richiedere un documento che il cliente ha già mandato è il modo
     * più diretto per fargli smettere di rispondere.
     *
     * @return Collection<int, DocumentRequest>
     */
    public function requestMissingFor(GrantApplication $application, ?User $actor = null, ?Carbon $due = null): Collection
    {
        $client = $application->client;

        if ($client === null) {
            return collect();
        }

        // Una pratica rimasta indietro chiede quello che il bando chiede oggi.
        app(GrantApplicationService::class)->syncRequiredDocuments($application, $actor);

        // Solo le fasi aperte: il cliente non deve sapere di quelle future.
        $requisiti = $application->openDocuments()->mandatory()->with(['requirement', 'documentType', 'clientDocument'])->get();
        $archivio = ClientDocument::query()->where('client_id', $client->id)->current()->get()->groupBy('document_type_id');
        $altrove = GrantApplicationDocument::query()
            ->whereIn('client_document_id', $archivio->flatten()->pluck('id'))
            ->where('grant_application_id', '!=', $application->id)
            ->pluck('client_document_id')
            ->flip();

        $create = collect();

        foreach ($requisiti as $requisito) {
            if ($requisito->document_type_id === null) {
                continue;
            }

            // Arrivato e ancora buono: collegato a questa pratica, o in archivio.
            // Un documento specifico di un'altra pratica non vale per questa.
            $specifico = $requisito->documentType?->is_base_document !== true || $requisito->documentType->isPerApplication();
            $buoni = ($archivio->get($requisito->document_type_id) ?? collect())
                ->when($specifico, fn ($files) => $files->reject(fn (ClientDocument $f): bool => $altrove->has($f->id)))
                ->when($requisito->clientDocument !== null, fn ($files) => $files->push($requisito->clientDocument))
                ->filter(fn (ClientDocument $f): bool => in_array(
                    $requisito->statusFor($f),
                    [GrantApplicationDocument::STATUS_PROVIDED, GrantApplicationDocument::STATUS_VERIFIED],
                    true
                ));

            if ($buoni->isNotEmpty()) {
                continue;
            }

            $create->push($this->request($client, [
                'document_type_id' => $requisito->document_type_id,
                'grant_application_id' => $application->id,
                'instructions' => $requisito->instructionsForClient(),
                'due_at' => $due,
            ], $actor));
        }

        return $create;
    }

    // ------------------------------------------------------------------
    // Chiusura
    // ------------------------------------------------------------------

    /**
     * Un documento è arrivato: chiude le richieste che lo aspettavano.
     *
     * Chiamato dal servizio che registra i documenti, non dal controller:
     * i documenti entrano da quattro strade diverse (staff, Area Cliente,
     * Drive, estrazione) e una chiusura agganciata a una sola di quelle
     * lascerebbe aperte le richieste soddisfatte dalle altre.
     *
     * @return int quante richieste si sono chiuse
     */
    public function markReceived(ClientDocument $document): int
    {
        if ($document->document_type_id === null) {
            return 0;
        }

        $richieste = DocumentRequest::query()
            ->where('client_id', $document->client_id)
            ->where('document_type_id', $document->document_type_id)
            ->pending()
            ->get();

        foreach ($richieste as $richiesta) {
            $richiesta->update([
                'status' => DocumentRequest::STATUS_RECEIVED,
                'fulfilled_document_id' => $document->id,
                'fulfilled_at' => Carbon::now(),
            ]);
        }

        return $richieste->count();
    }

    /**
     * Un file già in archivio risponde a questa pratica: smette di chiederlo.
     */
    public function markReceivedForApplication(GrantApplicationDocument $row, ClientDocument $document): void
    {
        DocumentRequest::query()
            ->where('grant_application_id', $row->grant_application_id)
            ->where('document_type_id', $row->document_type_id)
            ->pending()
            ->get()
            ->each(fn (DocumentRequest $request): bool => $request->update([
                'status' => DocumentRequest::STATUS_RECEIVED,
                'fulfilled_document_id' => $document->id,
                'fulfilled_at' => Carbon::now(),
            ]));
    }

    /**
     * Non serve più. Con il motivo, che è il dato utile fra sei mesi.
     */
    public function waive(DocumentRequest $request, User $actor, string $reason): DocumentRequest
    {
        $request->update([
            'status' => DocumentRequest::STATUS_WAIVED,
            'resolution_note' => $reason,
            'resolved_by' => $actor->id,
        ]);

        return $request->refresh();
    }

    /**
     * Un documento della pratica non è più richiesto: smette anche il sollecito.
     *
     * Non se lo stesso tipo serve ancora in un'altra fase della stessa pratica.
     */
    public function waiveForApplication(GrantApplicationDocument $row, User $actor, string $reason): void
    {
        $stillAsked = GrantApplicationDocument::query()
            ->where('grant_application_id', $row->grant_application_id)
            ->where('document_type_id', $row->document_type_id)
            ->inOpenPhases()
            ->exists();

        if ($row->document_type_id === null || $stillAsked) {
            return;
        }

        DocumentRequest::query()
            ->where('grant_application_id', $row->grant_application_id)
            ->where('document_type_id', $row->document_type_id)
            ->pending()
            ->get()
            ->each(fn (DocumentRequest $request): DocumentRequest => $this->waive($request, $actor, $reason));
    }

    /**
     * Chiesta per errore.
     *
     * Distinta da «non serve più»: una richiesta annullata non è mai stata
     * davvero necessaria, e nel registro le due cose raccontano storie
     * diverse a chi lo rilegge.
     */
    public function cancel(DocumentRequest $request, User $actor, ?string $reason = null): DocumentRequest
    {
        $request->update([
            'status' => DocumentRequest::STATUS_CANCELLED,
            'resolution_note' => $reason,
            'resolved_by' => $actor->id,
        ]);

        return $request->refresh();
    }

    // ------------------------------------------------------------------
    // Solleciti
    // ------------------------------------------------------------------

    /**
     * Le richieste che vanno sollecitate adesso.
     *
     * Scadute e non sollecitate di recente. L'intervallo minimo esiste per
     * una ragione precisa: un sollecito al giorno non accelera niente e fa
     * spostare il mittente nella cartella che non si legge.
     *
     * @return Collection<int, DocumentRequest>
     */
    public function dueForReminder(?Carbon $reference = null): Collection
    {
        $reference ??= Carbon::today();
        $soglia = $reference->copy()->subDays(self::REMINDER_INTERVAL_DAYS);

        return DocumentRequest::query()
            ->overdue($reference)
            ->stillNeeded()
            ->where(function ($query) use ($soglia): void {
                $query->whereNull('last_reminder_at')
                    ->orWhere('last_reminder_at', '<=', $soglia);
            })
            ->with(['client:id,tenant_id,company_name', 'documentType:id,name'])
            ->orderBy('due_at')
            ->get();
    }

    /**
     * Registra che il sollecito è partito.
     *
     * Si scrive **dopo** l'invio e non prima: segnare un sollecito che poi
     * non parte è peggio di non segnarlo, perché il registro direbbe che il
     * cliente è stato avvisato quando non lo è stato.
     */
    public function recordReminder(DocumentRequest $request, ?Carbon $at = null): DocumentRequest
    {
        $request->update([
            'reminder_count' => $request->reminder_count + 1,
            'last_reminder_at' => $at ?? Carbon::now(),
        ]);

        return $request->refresh();
    }

    // ------------------------------------------------------------------
    // Lettura
    // ------------------------------------------------------------------

    /**
     * Il registro di un cliente, per la scheda.
     *
     * @return array<string, mixed>
     */
    public function summary(Client $client, ?Carbon $reference = null): array
    {
        $reference ??= Carbon::today();

        $richieste = DocumentRequest::query()
            ->where('client_id', $client->id)
            ->with([
                'documentType:id,name',
                'requester:id,name',
                'application:id,code',
                'fulfilledDocument:id,title',
            ])
            ->orderByRaw("CASE status WHEN 'pending' THEN 0 ELSE 1 END")
            ->orderBy('due_at')
            ->orderByDesc('id')
            ->get();

        $aperte = $richieste->where('status', DocumentRequest::STATUS_PENDING);

        return [
            'requests' => $richieste->map(fn (DocumentRequest $r): array => [
                'id' => $r->id,
                'title' => $r->title,
                'instructions' => $r->instructions,
                'document_type' => $r->documentType?->name,
                'application_code' => $r->application?->code,
                'status' => $r->status,
                'status_label' => $r->statusLabel(),
                'due_at' => $r->due_at?->toDateString(),
                'is_overdue' => $r->isOverdue($reference),
                'days_overdue' => $r->daysOverdue($reference),
                'requested_at' => $r->requested_at?->toDateTimeString(),
                'requested_by' => $r->requester?->name,
                'reminder_count' => $r->reminder_count,
                'last_reminder_at' => $r->last_reminder_at?->toDateTimeString(),
                'fulfilled_at' => $r->fulfilled_at?->toDateTimeString(),
                'fulfilled_document' => $r->fulfilledDocument?->title,
                'resolution_note' => $r->resolution_note,
            ])->values()->all(),

            'counts' => [
                'pending' => $aperte->count(),
                'overdue' => $aperte->filter(
                    fn (DocumentRequest $r): bool => $r->isOverdue($reference)
                )->count(),
                'received' => $richieste->where('status', DocumentRequest::STATUS_RECEIVED)->count(),
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Supporto
    // ------------------------------------------------------------------

    /**
     * La richiesta aperta per lo stesso documento, se c'è.
     *
     * Il confronto è su tipo + pratica quando il tipo c'è; sul titolo quando
     * non c'è. Senza il titolo, due richieste diverse senza tipo («la
     * planimetria» e «il contratto d'affitto») si fonderebbero in una.
     */
    private function findPending(
        Client $client,
        ?int $documentTypeId,
        int|string|null $applicationId,
        string $title
    ): ?DocumentRequest {
        return DocumentRequest::query()
            ->where('client_id', $client->id)
            ->pending()
            ->when(
                $applicationId === null,
                fn ($query) => $query->whereNull('grant_application_id'),
                fn ($query) => $query->where('grant_application_id', $applicationId)
            )
            ->when(
                $documentTypeId === null,
                fn ($query) => $query->whereNull('document_type_id')->where('title', $title),
                fn ($query) => $query->where('document_type_id', $documentTypeId)
            )
            ->first();
    }

    private function resolveType(int|string|null $id): ?DocumentType
    {
        if (blank($id)) {
            return null;
        }

        return DocumentType::query()->find($id);
    }

    private function toDate(mixed $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value->copy()->startOfDay();
        }

        try {
            return Carbon::parse((string) $value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
