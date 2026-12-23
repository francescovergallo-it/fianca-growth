<?php

namespace App\Services\Grants;

use App\Enums\VariationRequestStatus;
use App\Models\GrantApplication;
use App\Models\InvestmentPlanItem;
use App\Models\InvestmentPlanVersion;
use App\Models\User;
use App\Models\VariationRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Le richieste di variazione: una porta sola per cambiare il piano.
 *
 * La regola che regge il servizio
 * -------------------------------
 * **Prima dell'approvazione non modifica nulla.** Una richiesta che cambiasse
 * il piano in attesa di risposta darebbe un piano che non è né quello
 * presentato né quello approvato: in istruttoria non si saprebbe più quale si
 * sta rendicontando, e il confronto fra progetto e documenti perderebbe il suo
 * riferimento.
 *
 * Gli stati non si saltano
 * ------------------------
 * `bozza` → `in_valutazione_interna` → `inviata` → `approvata` | `respinta`.
 * «Approvata» senza essere mai stata inviata sarebbe una variazione che l'ente
 * non ha mai visto, e il piano cambierebbe su un'autorizzazione che non
 * esiste. Per questo i passaggi sono una macchina a stati e non un campo
 * libero.
 *
 * La traccia
 * ----------
 * La versione di piano generata resta legata alla richiesta che l'ha
 * autorizzata. Senza quel legame, fra un anno nessuno sa perché il piano è
 * cambiato — e il «perché» è la prima domanda di qualunque controllo.
 */
class VariationRequestService
{
    public function __construct(private readonly InvestmentPlanService $plans) {}

    /**
     * @param  array<string, mixed>  $dati
     */
    public function create(
        GrantApplication $pratica,
        array $dati,
        ?User $attore = null,
        string $origine = VariationRequest::ORIGIN_STUDIO,
    ): VariationRequest {
        $descrizione = trim((string) ($dati['description'] ?? ''));

        if ($descrizione === '') {
            throw new RuntimeException('Una richiesta senza descrizione non si può valutare.');
        }

        $tipo = (string) ($dati['type'] ?? VariationRequest::TYPE_ALTRO);

        if (! array_key_exists($tipo, VariationRequest::TYPES)) {
            throw new RuntimeException(sprintf('Tipo di variazione «%s» non riconosciuto.', $tipo));
        }

        /*
         * La voce di origine deve appartenere a QUESTA pratica.
         *
         * Senza il controllo si potrebbe spostare un importo dal piano di
         * un'altra azienda: la richiesta sembrerebbe coerente, e
         * l'approvazione genererebbe una versione di piano con una voce che
         * non c'entra.
         */
        $origineId = $dati['from_investment_plan_item_id'] ?? null;

        if ($origineId !== null) {
            $voce = InvestmentPlanItem::query()->find($origineId);

            $versioneVoce = $voce?->version;

            if ($voce === null
                || $versioneVoce === null
                || (int) $versioneVoce->grant_application_id !== (int) $pratica->id) {
                throw new RuntimeException(
                    'La voce di origine non appartiene al piano di questa pratica.'
                );
            }
        }

        $richiesta = new VariationRequest([
            'grant_application_id' => $pratica->id,
            'type' => $tipo,
            'description' => $descrizione,
            'reason' => $dati['reason'] ?? null,
            'from_investment_plan_item_id' => $origineId,
            'to_grant_expense_category_id' => $dati['to_grant_expense_category_id'] ?? null,
            'to_expense_taxonomy_subcategory_id' => $dati['to_expense_taxonomy_subcategory_id'] ?? null,
            'amount' => $dati['amount'] ?? null,
            'status' => VariationRequestStatus::Bozza,
            'origin' => $origine,
        ]);

        $richiesta->tenant_id = $pratica->tenant_id ?? 'default';
        $richiesta->created_by = $attore?->id;
        $richiesta->save();

        return $richiesta;
    }

    /**
     * Passa a uno stato successivo, se la macchina lo ammette.
     */
    public function transition(
        VariationRequest $richiesta,
        VariationRequestStatus $nuovo,
        ?User $attore = null,
        ?string $nota = null,
    ): VariationRequest {
        if (! $richiesta->status->canMoveTo($nuovo)) {
            throw new RuntimeException(sprintf(
                'Da «%s» non si passa a «%s».%s',
                $richiesta->status->label(),
                $nuovo->label(),
                $nuovo === VariationRequestStatus::Approvata
                    ? ' Una variazione si approva solo dopo essere stata inviata all\'ente: '
                        .'altrimenti il piano cambierebbe su un\'autorizzazione che non esiste.'
                    : ''
            ));
        }

        return DB::transaction(function () use ($richiesta, $nuovo, $attore, $nota): VariationRequest {
            $aggiornamento = ['status' => $nuovo];

            if ($nuovo === VariationRequestStatus::Inviata && $richiesta->submitted_at === null) {
                $aggiornamento['submitted_at'] = Carbon::today();
            }

            if ($nuovo->isClosed()) {
                $aggiornamento['answered_at'] = Carbon::today();
                $aggiornamento['decided_by'] = $attore?->id;
                $aggiornamento['answer_note'] = $nota ?? $richiesta->answer_note;
            }

            $richiesta->update($aggiornamento);

            if ($nuovo === VariationRequestStatus::Approvata) {
                $this->applyToPlan($richiesta, $attore);
            }

            return $richiesta->refresh();
        });
    }

    /**
     * Genera la nuova versione del piano da una variazione approvata.
     *
     * Solo da qui, e solo su `approvata`: è l'unica porta fra una richiesta e
     * il piano.
     */
    public function applyToPlan(VariationRequest $richiesta, ?User $attore = null): ?InvestmentPlanVersion
    {
        if (! $richiesta->status->changesThePlan()) {
            throw new RuntimeException(
                'Solo una variazione approvata modifica il piano: prima dell\'approvazione '
                .'il piano resta quello presentato.'
            );
        }

        if ($richiesta->resulting_plan_version_id !== null) {
            /*
             * Idempotente: una seconda approvazione non genera una seconda
             * versione.
             *
             * Senza il controllo, un doppio clic produrrebbe due versioni
             * identiche e la pratica avrebbe due piani «correnti» a distanza
             * di un secondo - e il confronto fra versioni diventerebbe
             * illeggibile.
             */
            return $richiesta->resultingVersion;
        }

        $pratica = $richiesta->application;

        if ($pratica === null) {
            throw new RuntimeException('La richiesta non è collegata a nessuna pratica.');
        }

        $corrente = $this->plans->currentVersion($pratica);

        if ($corrente === null) {
            throw new RuntimeException(
                'La pratica non ha un piano investimenti: non c\'è niente da variare.'
            );
        }

        $attore ??= $richiesta->createdBy;

        if ($attore === null) {
            throw new RuntimeException(
                'Serve un utente per registrare la nuova versione del piano: una versione '
                .'senza autore non si può ricondurre a nessuna decisione.'
            );
        }

        /*
         * Le voci della nuova versione: una copia con lo spostamento
         * applicato.
         *
         * La voce di origine scende dell'importo, la destinazione sale. Se la
         * destinazione non esiste ancora nel piano, si aggiunge: una
         * variazione approvata che non si potesse applicare perché «manca la
         * riga» sarebbe un'autorizzazione inutilizzabile.
         *
         * Senza un capitolo di arrivo l'importo resta in quello di partenza:
         * una variazione sposta soldi, non li fa sparire dal totale.
         */
        $voci = [];
        $importo = (float) ($richiesta->amount ?? 0);
        $applicato = false;
        $capitoloArrivo = $richiesta->to_grant_expense_category_id;

        foreach ($corrente->items()->with('category')->get() as $voce) {
            $riga = [
                'grant_expense_category_id' => $voce->grant_expense_category_id,
                'description' => $voce->description,
                'planned_amount' => (float) $voce->planned_amount,
                'supplier_id' => $voce->supplier_id,
                'quote_reference' => $voce->quote_reference,
                'quote_document_id' => $voce->quote_document_id,
                'expected_invoice_date' => $voce->expected_invoice_date,
                'notes' => $voce->notes,
                'previous_item_id' => $voce->id,
            ];

            if ((int) $voce->id === (int) $richiesta->from_investment_plan_item_id && $importo > 0) {
                if ($importo > $riga['planned_amount'] + 0.009) {
                    throw new RuntimeException(
                        'L\'importo della variazione supera quello previsto sulla voce: '
                        .'approvandola, la voce andrebbe sotto zero.'
                    );
                }

                $riga['planned_amount'] = round($riga['planned_amount'] - $importo, 2);
                $riga['notes'] = trim(
                    (string) $riga['notes']
                    .sprintf("\nVariazione #%d: -%s €.", $richiesta->id, number_format($importo, 2, ',', '.'))
                );
                $applicato = true;
                $capitoloArrivo ??= $voce->grant_expense_category_id;
            }

            $voci[] = $riga;
        }

        if (! $applicato && $importo > 0 && $richiesta->from_investment_plan_item_id !== null) {
            throw new RuntimeException(
                'La voce da cui spostare l\'importo non c\'è più nel piano vigente: '
                .'prepara una nuova richiesta partendo dal piano di oggi.'
            );
        }

        if ($applicato) {
            $voci[] = [
                'grant_expense_category_id' => $capitoloArrivo,
                'description' => $richiesta->toSubcategory === null
                    ? $richiesta->description
                    : $richiesta->toSubcategory->name,
                'planned_amount' => $importo,
                'supplier_id' => null,
                'quote_reference' => null,
                'quote_document_id' => null,
                'expected_invoice_date' => null,
                'notes' => sprintf('Da variazione #%d approvata il %s.',
                    $richiesta->id,
                    ($richiesta->answered_at ?? Carbon::today())->format('d/m/Y')
                ),
            ];
        }

        $versione = $this->plans->createVersion(
            $pratica,
            InvestmentPlanVersion::KIND_VARIANT,
            $voci,
            $attore,
            sprintf(
                'Variazione #%d (%s): %s',
                $richiesta->id,
                $richiesta->typeLabel(),
                $richiesta->description
            )
        );

        $richiesta->update(['resulting_plan_version_id' => $versione->id]);

        return $versione;
    }

    /**
     * Le richieste aperte di una pratica, per la pagina.
     *
     * @return array<int, array<string, mixed>>
     */
    public function openFor(GrantApplication $pratica): array
    {
        return VariationRequest::query()
            ->where('grant_application_id', $pratica->id)
            ->openRequests()
            ->with(['fromItem.category', 'toCategory', 'toSubcategory'])
            ->orderByDesc('id')
            ->get()
            ->map(fn (VariationRequest $r): array => [
                'id' => $r->id,
                'type' => $r->type,
                'type_label' => $r->typeLabel(),
                'description' => $r->description,
                'amount' => $r->amount,
                'status' => $r->status->value,
                'status_label' => $r->status->label(),
                'from' => $r->fromItem?->description,
                'from_category' => $r->fromItem?->category?->label(),
                'to_category' => $r->toCategory?->label(),
                'to_subcategory' => $r->toSubcategory?->name,
                'moves_between_categories' => $r->movesBetweenCategories(),
                'origin' => $r->origin,
                'from_client' => $r->isFromClient(),
                'submitted_at' => $r->submitted_at?->toDateString(),
                'allowed_next' => array_map(
                    fn (VariationRequestStatus $s): array => [
                        'value' => $s->value,
                        'label' => $s->label(),
                    ],
                    $r->status->allowedNext()
                ),
            ])
            ->values()
            ->all();
    }
}
