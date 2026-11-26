<?php

namespace App\Services\Grants;

use App\Models\GrantApplication;
use App\Models\IntegrationRequest;
use App\Models\IntegrationRequestItem;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Le richieste d'integrazione dalla Regione.
 *
 * Il problema vero non è il software
 * ----------------------------------
 * La PEC arriva **al cliente**, e il termine decorre da quel momento. Il tempo
 * fra l'arrivo e il momento in cui lo studio lo sa è tempo tolto alla
 * risposta, e non lo si recupera lavorando più in fretta.
 *
 * Per questo: il pulsante in Area Cliente che la carica subito, la data di
 * **ricezione** distinta da quella di registrazione, e `origin` che registra
 * da dove è entrata — se arrivano quasi tutte dal cliente a giorni di
 * distanza, il problema è il canale, e il numero lo dice.
 *
 * Il termine si propone, non si calcola
 * -------------------------------------
 * Quando il bando dichiara un termine standard lo si propone. Non lo si
 * applica: un termine calcolato sbagliato è peggio di un termine assente,
 * perché fa organizzare il lavoro su una data che l'ente non riconosce.
 */
class IntegrationRequestService
{
    /**
     * Registra una richiesta d'integrazione.
     *
     * @param  array<string, mixed>  $dati
     */
    public function create(
        GrantApplication $pratica,
        array $dati,
        ?User $attore = null,
        string $origine = IntegrationRequest::ORIGIN_STUDIO,
    ): IntegrationRequest {
        $ricezione = $dati['received_at'] ?? null;

        if (blank($ricezione)) {
            throw new RuntimeException(
                'Serve la data di ricezione della PEC: il termine decorre da quando l\'ente '
                .'ha scritto, non da quando la registriamo.'
            );
        }

        return DB::transaction(function () use ($pratica, $dati, $attore, $origine, $ricezione): IntegrationRequest {
            $richiesta = IntegrationRequest::query()->create([
                'grant_application_id' => $pratica->id,
                'received_at' => $ricezione,
                'pec_document_id' => $dati['pec_document_id'] ?? null,
                'portal_reference' => $dati['portal_reference'] ?? null,
                'due_date' => $dati['due_date'] ?? null,
                'subject' => $dati['subject'] ?? null,
                'origin' => $origine,
                'notes' => $dati['notes'] ?? null,
                'created_by' => $attore?->id,
            ]);

            foreach ($dati['items'] ?? [] as $indice => $elemento) {
                $this->addItem($richiesta, $elemento, (int) $indice);
            }

            return $richiesta->refresh();
        });
    }

    /**
     * Il termine proposto dal bando, se lo dichiara.
     *
     * Restituisce null quando il bando non dice niente, e la pagina lo scrive:
     * un termine proposto a caso diventa il termine, perché nessuno rilegge un
     * campo già compilato.
     */
    public function proposedDueDate(GrantApplication $pratica, Carbon $ricezione): ?Carbon
    {
        $giorni = $pratica->program?->integration_response_days;

        if ($giorni === null || $giorni <= 0) {
            return null;
        }

        return $ricezione->copy()->addDays((int) $giorni);
    }

    /**
     * @param  array<string, mixed>  $dati
     */
    public function addItem(
        IntegrationRequest $richiesta,
        array $dati,
        ?int $ordine = null,
    ): IntegrationRequestItem {
        $descrizione = trim((string) ($dati['description'] ?? ''));

        if ($descrizione === '') {
            throw new RuntimeException(
                'Un elemento senza descrizione non si può chiedere a nessuno.'
            );
        }

        $responsabile = (string) ($dati['responsible'] ?? IntegrationRequestItem::RESPONSIBLE_COMPANY);

        if (! array_key_exists($responsabile, IntegrationRequestItem::RESPONSIBLES)) {
            throw new RuntimeException(sprintf('Responsabile «%s» non riconosciuto.', $responsabile));
        }

        return IntegrationRequestItem::query()->create([
            'integration_request_id' => $richiesta->id,
            'description' => $descrizione,
            'responsible' => $responsabile,
            'status' => $dati['status'] ?? IntegrationRequestItem::STATUS_REQUESTED,
            'document_id' => $dati['document_id'] ?? null,
            'notes' => $dati['notes'] ?? null,
            'sort_order' => $ordine ?? (int) ($dati['sort_order'] ?? 0),
        ]);
    }

    /**
     * Marca un elemento come fornito.
     */
    public function provideItem(
        IntegrationRequestItem $elemento,
        ?int $documentoId = null,
        ?string $nota = null,
    ): IntegrationRequestItem {
        $elemento->update([
            'status' => IntegrationRequestItem::STATUS_PROVIDED,
            'document_id' => $documentoId ?? $elemento->document_id,
            'notes' => $nota ?? $elemento->notes,
        ]);

        $this->refreshStatus($elemento->request);

        return $elemento->refresh();
    }

    /**
     * Marca un elemento come non applicabile, con il motivo.
     */
    public function dismissItem(IntegrationRequestItem $elemento, string $motivo): IntegrationRequestItem
    {
        if (trim($motivo) === '') {
            /*
             * «Non applicabile» senza motivo è indistinguibile da una
             * dimenticanza, e in una risposta all'ente è esattamente la riga
             * su cui verrà chiesto conto.
             */
            throw new RuntimeException(
                'Serve il motivo: «non applicabile» senza spiegazione, in una risposta '
                .'all\'ente, è la riga su cui verrà chiesto conto.'
            );
        }

        $elemento->update([
            'status' => IntegrationRequestItem::STATUS_NOT_APPLICABLE,
            'notes' => $motivo,
        ]);

        $this->refreshStatus($elemento->request);

        return $elemento->refresh();
    }

    /**
     * Ricalcola lo stato dalla situazione degli elementi.
     *
     * Non tocca `inviata` né `chiusa`: dipendono da un atto esterno — la
     * risposta è stata caricata sul portale — e ricalcolarli li cancellerebbe
     * al primo elemento aggiunto dopo l'invio.
     */
    public function refreshStatus(?IntegrationRequest $richiesta): ?string
    {
        if ($richiesta === null || $richiesta->isClosed()) {
            return $richiesta?->status;
        }

        $elementi = $richiesta->items()->get();

        if ($elementi->isEmpty()) {
            return $richiesta->status;
        }

        $daImpresa = $elementi
            ->where('status', IntegrationRequestItem::STATUS_REQUESTED)
            ->where('responsible', IntegrationRequestItem::RESPONSIBLE_COMPANY)
            ->count();

        $daChiunque = $elementi->where('status', IntegrationRequestItem::STATUS_REQUESTED)->count();

        $nuovo = match (true) {
            $daChiunque === 0 => IntegrationRequest::STATUS_READY,

            /*
             * «In attesa dell'impresa» solo se manca SOLO roba sua.
             *
             * Se manca anche qualcosa dello studio, lo stato giusto è «in
             * lavorazione»: dire «in attesa dell'impresa» scaricherebbe
             * l'attesa sul cliente mentre c'è del lavoro da fare qui, e il
             * cliente lo scoprirebbe sollecitato per un ritardo non suo.
             */
            $daImpresa === $daChiunque => IntegrationRequest::STATUS_WAITING_CLIENT,

            default => IntegrationRequest::STATUS_IN_PROGRESS,
        };

        if ($nuovo !== $richiesta->status) {
            $richiesta->update(['status' => $nuovo]);
        }

        return $nuovo;
    }

    /**
     * Registra l'invio della risposta.
     *
     * Non si può inviare una risposta con elementi ancora da fornire: la
     * piattaforma non manda niente all'ente, ma marcarla «inviata» mentre
     * manca un documento farebbe chiudere la pratica su una risposta
     * incompleta — e l'incompletezza la contesterebbe l'ente.
     */
    public function markSent(
        IntegrationRequest $richiesta,
        ?int $documentoRisposta = null,
        ?int $documentoRicevuta = null,
        ?Carbon $data = null,
    ): IntegrationRequest {
        $mancanti = $richiesta->items()
            ->where('status', IntegrationRequestItem::STATUS_REQUESTED)
            ->count();

        if ($mancanti > 0) {
            throw new RuntimeException(sprintf(
                'Ci sono ancora %d element%s da fornire: una risposta marcata «inviata» '
                .'mentre manca un documento farebbe chiudere la pratica su una risposta '
                .'incompleta.',
                $mancanti,
                $mancanti === 1 ? 'o' : 'i'
            ));
        }

        $richiesta->update([
            'status' => IntegrationRequest::STATUS_SENT,
            'answered_at' => $data ?? Carbon::today(),
            'answer_document_id' => $documentoRisposta ?? $richiesta->answer_document_id,
            'receipt_document_id' => $documentoRicevuta ?? $richiesta->receipt_document_id,
        ]);

        return $richiesta->refresh();
    }

    /**
     * Il quadro delle richieste di una pratica.
     *
     * @return array<string, mixed>
     */
    public function summary(GrantApplication $pratica): array
    {
        $richieste = IntegrationRequest::query()
            ->where('grant_application_id', $pratica->id)
            ->with(['items', 'pecDocument'])
            ->orderByDesc('received_at')
            ->get();

        $righe = $richieste->map(fn (IntegrationRequest $r): array => [
            'id' => $r->id,
            'received_at' => $r->received_at->toDateString(),
            'due_date' => $r->due_date?->toDateString(),
            'days_left' => $r->daysLeft(),
            'is_overdue' => $r->isOverdue(),
            'status' => $r->status,
            'status_label' => $r->statusLabel(),
            'subject' => $r->subject,
            'portal_reference' => $r->portal_reference,
            'origin' => $r->origin,
            'from_client' => $r->isFromClient(),
            'has_pec' => $r->pec_document_id !== null,

            /*
             * Il termine mancante si dichiara.
             *
             * Una richiesta senza termine non è «senza fretta»: è una
             * richiesta di cui non sappiamo la scadenza, e la differenza
             * decide se va in cima all'elenco.
             */
            'due_date_missing' => $r->due_date === null,

            'items' => $r->items->map(fn (IntegrationRequestItem $i): array => [
                'id' => $i->id,
                'description' => $i->description,
                'responsible' => $i->responsible,
                'responsible_label' => $i->responsibleLabel(),
                'status' => $i->status,
                'status_label' => $i->statusLabel(),
                'has_document' => $i->document_id !== null,
                'provided_without_document' => $i->providedWithoutDocument(),
                'notes' => $i->notes,
            ])->values()->all(),

            'items_total' => $r->items->count(),
            'items_pending' => $r->items->where('status', IntegrationRequestItem::STATUS_REQUESTED)->count(),
        ])->values()->all();

        return [
            'requests' => $righe,
            'open_count' => $richieste->filter(
                fn (IntegrationRequest $r): bool => ! $r->isClosed()
            )->count(),
            'overdue_count' => $richieste->filter(
                fn (IntegrationRequest $r): bool => $r->isOverdue()
            )->count(),

            /*
             * Quante sono entrate dal cliente: misura il canale, non le
             * persone.
             *
             * Se la PEC arriva quasi sempre dal cliente, il problema non e' la
             * piattaforma ne' chi la usa: e' che l'ente scrive a un indirizzo
             * che nessuno guarda in giornata.
             */
            'from_client_count' => $richieste->filter(
                fn (IntegrationRequest $r): bool => $r->isFromClient()
            )->count(),
        ];
    }
}
