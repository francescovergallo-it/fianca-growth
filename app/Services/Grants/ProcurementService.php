<?php

namespace App\Services\Grants;

use App\Enums\ExpenseNature;
use App\Enums\ExpenseStatus;
use App\Enums\InvoicingMode;
use App\Enums\ProcurementDocumentRole;
use App\Enums\ProcurementStatus;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\Expense;
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Procurement;
use App\Models\ProcurementDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Il ciclo documentale di un acquisto: checklist e stato.
 *
 * Due scelte reggono tutto il servizio
 * ------------------------------------
 * **La checklist si genera, non si compila.** Dipende dalla natura della spesa
 * e dalla modalità di fatturazione: il DDT si pretende per un bene fisico e
 * non per un software, il saldo per un acconto-saldo e non per una fattura
 * unica. Una checklist uguale per tutti insegnerebbe a marcare «non
 * applicabile» senza guardare — e a quel punto segnala solo il fastidio di
 * chiuderla.
 *
 * **Lo stato si calcola, non si scrive.** La verità sono i documenti e i
 * pagamenti presenti. Uno stato scritto a mano diverge dai fatti al primo
 * documento caricato da qualcun altro, e poi nessuno si fida più della
 * colonna: si riapre ogni dossier per guardare, che è il lavoro che quel campo
 * doveva togliere.
 *
 * La soglia di «completo»
 * -----------------------
 * Pretende **due** cose insieme: tutto fatturato e pagato per intero, e tutti
 * i documenti obbligatori presenti. Un acquisto pagato al 90% con le carte a
 * posto si rendiconterebbe per una cifra che non è stata spesa; uno pagato al
 * 100% senza il DDT non si dimostra. Nessuna delle due basta da sola.
 */
class ProcurementService
{
    public function __construct(
        private readonly IncentiveEffectChecker $incentive,
        private readonly CompanyAggregationService $groups,
    ) {}

    /**
     * Registra un acquisto.
     *
     * @param  array<string, mixed>  $dati
     */
    public function create(GrantApplication $pratica, array $dati, ?User $attore = null): Procurement
    {
        $descrizione = trim((string) ($dati['description'] ?? ''));

        if ($descrizione === '') {
            throw new RuntimeException('Un acquisto senza descrizione non si registra: nessuno lo ritroverebbe.');
        }

        return DB::transaction(function () use ($pratica, $dati, $attore, $descrizione): Procurement {
            $sottocategoriaId = $dati['expense_taxonomy_subcategory_id'] ?? null;

            /*
             * La natura si EREDITA dalla sottocategoria, se non è indicata.
             *
             * È il dato da cui dipende la checklist, e chiederlo due volte
             * (nel catalogo e qui) sarebbe il modo di averlo diverso nei due
             * posti. Resta modificabile: obbligare a creare una
             * sottocategoria nuova per un caso particolare riempirebbe il
             * catalogo di voci create per aggirare un campo.
             */
            $natura = $dati['nature'] ?? null;

            if ($natura === null && $sottocategoriaId !== null) {
                $sotto = ExpenseTaxonomySubcategory::query()->find($sottocategoriaId);
                $natura = $sotto?->nature?->value;
            }

            $natura = is_string($natura)
                ? (ExpenseNature::tryFrom($natura) ?? ExpenseNature::BeneFisico)
                : ($natura instanceof ExpenseNature ? $natura : ExpenseNature::BeneFisico);

            $modalita = $dati['invoicing_mode'] ?? null;
            $modalita = is_string($modalita)
                ? (InvoicingMode::tryFrom($modalita) ?? InvoicingMode::Unica)
                : ($modalita instanceof InvoicingMode ? $modalita : InvoicingMode::Unica);

            /*
             * Il leasing porta con sé la sua modalità.
             *
             * Un acquisto di natura «leasing» fatturato «unica» sarebbe una
             * contraddizione che nessun controllo successivo riprenderebbe: la
             * checklist chiederebbe una fattura di saldo che non esisterà mai,
             * e il ciclo resterebbe aperto per sempre.
             */
            if ($natura === ExpenseNature::Leasing) {
                $modalita = InvoicingMode::CanoniLeasing;
            }

            $acquisto = new Procurement([
                'grant_application_id' => $pratica->id,
                'investment_plan_item_id' => $dati['investment_plan_item_id'] ?? null,
                'supplier_id' => $dati['supplier_id'] ?? null,
                'expense_taxonomy_subcategory_id' => $sottocategoriaId,
                'description' => $descrizione,
                'contract_amount' => $dati['contract_amount'] ?? null,
                'nature' => $natura,
                'invoicing_mode' => $modalita,
                'status' => ProcurementStatus::Aperto,
                'notes' => $dati['notes'] ?? null,
            ]);

            $acquisto->tenant_id = $pratica->tenant_id ?? 'default';
            $acquisto->created_by = $attore?->id;
            $acquisto->updated_by = $attore?->id;
            $acquisto->save();

            return $acquisto;
        });
    }

    /**
     * Allega un documento dell'azienda a un acquisto, con un ruolo.
     */
    public function attach(
        Procurement $acquisto,
        ClientDocument $documento,
        ProcurementDocumentRole $ruolo,
        ?User $attore = null,
        ?string $note = null,
    ): ProcurementDocument {
        /*
         * Il documento deve essere dell'azienda della pratica.
         *
         * Senza il controllo si potrebbe allegare la fattura di un altro
         * cliente: il dossier sembrerebbe completo, e il riepilogo per l'ente
         * porterebbe una spesa che non è di questa impresa.
         */
        $clienteDellaPratica = $acquisto->application?->client_id;

        if ($clienteDellaPratica !== null
            && (int) $documento->client_id !== (int) $clienteDellaPratica) {
            throw new RuntimeException(
                'Il documento appartiene a un\'altra azienda: non si allega a questa pratica.'
            );
        }

        $riga = ProcurementDocument::query()->firstOrNew([
            'procurement_id' => $acquisto->id,
            'client_document_id' => $documento->id,
            'role' => $ruolo->value,
        ]);

        $riga->fill([
            'procurement_id' => $acquisto->id,
            'client_document_id' => $documento->id,
            'role' => $ruolo->value,
            'notes' => $note ?? $riga->notes,
            'attached_by' => $attore === null ? $riga->attached_by : $attore->id,
        ]);

        $riga->save();

        $this->refreshStatus($acquisto);

        return $riga;
    }

    public function detach(ProcurementDocument $riga): void
    {
        $acquisto = $riga->procurement;

        $riga->delete();

        if ($acquisto !== null) {
            $this->refreshStatus($acquisto);
        }
    }

    // ------------------------------------------------------------------
    // La checklist
    // ------------------------------------------------------------------

    /**
     * I passi del ciclo documentale, con lo stato di ognuno.
     *
     * Cinque stati per passo, e la differenza fra due di essi è il punto:
     * **`non_applicabile`** è una risposta motivata («un software non ha
     * consegna»), mentre **`mancante`** è una cosa da fare. Fonderli
     * trasformerebbe la checklist in un elenco di caselle da spuntare.
     *
     * @return array<int, array<string, mixed>>
     */
    public function checklist(Procurement $acquisto): array
    {
        $passi = [];

        // --- 1. Avvio della spesa: ne basta uno ---
        $avvio = ProcurementDocumentRole::startingRoles();

        $passi[] = [
            'key' => 'avvio',
            'label' => 'Avvio della spesa',
            'detail' => 'Contratto, oppure preventivo accettato, oppure conferma d\'ordine. Almeno uno.',
            'status' => $acquisto->hasRole($avvio) ? 'caricato' : 'mancante',
            'roles' => array_map(fn ($r) => $r->value, $avvio),

            /*
             * Il preventivo da solo NON apre la spesa.
             *
             * È il documento che può essere datato prima della domanda, e per
             * questo non dimostra nessun impegno: l'impegno è
             * l'accettazione. Contarlo come avvio farebbe risultare avviata
             * una spesa che nessuno ha ancora ordinato.
             */
            'note' => $acquisto->hasRole(ProcurementDocumentRole::Preventivo)
                && ! $acquisto->hasRole($avvio)
                    ? 'C\'è il preventivo ma non la sua accettazione: il preventivo da solo '
                        .'non dimostra l\'impegno di spesa.'
                    : null,
        ];

        // --- 2. Fatture ---
        $passi[] = $this->passoFatture($acquisto);

        // --- 3. Consegna ---
        $passi[] = $this->passoConsegna($acquisto);

        // --- 4. Pagamento ---
        $passi[] = $this->passoPagamento($acquisto);

        // --- 4-bis. Effetto incentivazione ---
        $passi[] = $this->passoIncentivazione($acquisto);

        // --- 5. Estratto conto ---
        $passi[] = [
            'key' => 'estratto_conto',
            'label' => 'Estratto conto con il movimento evidenziato',
            'detail' => 'Estratto conto ufficiale della banca, con gli altri movimenti oscurati.',
            'status' => $acquisto->hasRole(ProcurementDocumentRole::EstrattoConto)
                ? 'caricato'
                : 'mancante',
            'roles' => [ProcurementDocumentRole::EstrattoConto->value],
            'note' => null,
        ];

        // --- 6. Liberatoria ---
        $passi[] = [
            'key' => 'liberatoria',
            'label' => 'Liberatoria del fornitore',
            'detail' => 'Buona prassi. L\'obbligatorietà dipende dal bando.',
            'status' => $acquisto->hasRole(ProcurementDocumentRole::Liberatoria)
                ? 'caricato'
                : 'mancante',
            'roles' => [ProcurementDocumentRole::Liberatoria->value],

            /*
             * Non obbligatoria finché il bando non lo dice.
             *
             * [CHIEDERE] L'obbligatorietà è configurabile per bando, e il
             * campo non c'è ancora: finché manca, la liberatoria è un passo
             * consigliato e non blocca «completo». Renderla obbligatoria per
             * tutti bloccherebbe acquisti che il bando considera a posto.
             */
            'optional' => true,
            'note' => 'Consigliata: non blocca il completamento finché il bando non la pretende.',
        ];

        // --- 7. Piano rate, solo per il leasing ---
        if ($acquisto->invoicing_mode->requiresInstalmentPlan()) {
            $passi[] = [
                'key' => 'piano_rate',
                'label' => 'Piano rate dal contratto di leasing',
                'detail' => 'Il piano canoni deve risultare dal contratto.',
                'status' => $acquisto->hasRole([
                    ProcurementDocumentRole::PianoRate,
                    ProcurementDocumentRole::ContrattoLeasing,
                ]) ? 'caricato' : 'mancante',
                'roles' => [
                    ProcurementDocumentRole::PianoRate->value,
                    ProcurementDocumentRole::ContrattoLeasing->value,
                ],
                'note' => null,
            ];
        }

        // --- 8. Perizia giurata, solo se il fornitore è collegato ---
        $perizia = $this->passoPerizia($acquisto);

        if ($perizia !== null) {
            $passi[] = $perizia;
        }

        return $passi;
    }

    /**
     * La perizia giurata, quando il fornitore è un'impresa collegata.
     *
     * Il passo compare solo quando serve guardarci:
     *
     * - **il fornitore è collegato**: la sua partita IVA è quella di
     *   un'impresa dell'impresa unica del cliente. Il passo è obbligatorio,
     *   salvo che il bando dica di no (`requires_sworn_appraisal_related`
     *   false). Nullo = si pretende: il verso prudente è chiedere un documento
     *   che forse non serve, non mandare all'ente una spesa inammissibile;
     * - **il gruppo non è ricostruito per intero**: non si può escludere che
     *   il fornitore sia collegato. Il passo è facoltativo e lo dice — tacere
     *   sarebbe dichiarare «non collegato» su un gruppo di cui manca un pezzo;
     * - **il bando la chiede comunque**, sempre o «solo in certi casi»: nel
     *   secondo caso il passo è facoltativo e riporta quali.
     *
     * In tutti gli altri casi non compare: un passo «non applicabile» su ogni
     * acquisto da fornitore terzo riempirebbe la checklist di righe inutili.
     *
     * @return array<string, mixed>|null
     */
    private function passoPerizia(Procurement $acquisto): ?array
    {
        $cliente = $acquisto->application?->client;
        $fornitore = $acquisto->supplier;

        $generale = $acquisto->application?->program?->sworn_appraisal;

        if ($cliente === null || ($fornitore === null && $generale !== GrantProgram::APPRAISAL_REQUIRED)) {
            return null;
        }

        $gruppo = $this->groups->singleUndertaking($cliente);

        $partitaIva = $this->normalizzaPartitaIva($fornitore?->vat_number);

        $collegato = $partitaIva !== null && Client::query()
            ->whereIn('id', array_diff($gruppo['client_ids'], [$cliente->id]))
            ->get(['id', 'vat_number'])
            ->contains(fn (Client $c): bool => $this->normalizzaPartitaIva($c->vat_number) === $partitaIva);

        $base = [
            'key' => 'perizia_giurata',
            'label' => 'Perizia giurata sul valore della fornitura',
            'roles' => [ProcurementDocumentRole::PeriziaGiurata->value],
        ];

        $presente = $acquisto->hasRole(ProcurementDocumentRole::PeriziaGiurata);
        $condizione = $generale === GrantProgram::APPRAISAL_CONDITIONAL
            ? 'Il bando chiede la perizia solo in certi casi: '
                .($acquisto->application->program->sworn_appraisal_condition ?? 'quali, non è indicato').'.'
            : null;

        if ($collegato) {
            $richiesta = $acquisto->application->program?->requires_sworn_appraisal_related;

            return $base + [
                'detail' => 'Il fornitore risulta un\'impresa collegata al beneficiario.',
                'status' => $presente ? 'caricato' : 'mancante',
                'optional' => $richiesta === false && $generale !== GrantProgram::APPRAISAL_REQUIRED,
                'note' => match ($richiesta) {
                    false => 'Il bando dichiara che la perizia non serve per le forniture da collegate.',
                    true => 'Il bando la pretende: senza, la spesa da una collegata non è ammissibile.',
                    default => 'Il bando non dichiara se la pretende: si chiede, perché senza la spesa '
                        .'da una collegata rischia di non essere ammissibile. Va verificato sull\'Avviso.',
                },
            ];
        }

        if ($generale === GrantProgram::APPRAISAL_REQUIRED) {
            return $base + [
                'detail' => 'Il bando la chiede per ogni acquisto.'
                    .(filled($acquisto->application->program->sworn_appraisal_condition) ? ' Per che cosa: '.$acquisto->application->program->sworn_appraisal_condition : ''),
                'status' => $presente ? 'caricato' : 'mancante',
                'optional' => false,
                'note' => null,
            ];
        }

        if (! $gruppo['complete']) {
            return $base + [
                'detail' => 'Non si può escludere che il fornitore sia collegato.',
                'status' => $presente ? 'caricato' : 'da_verificare',
                'optional' => true,
                'note' => trim($condizione.' '.sprintf(
                    'La struttura del gruppo non è completa (mancano: %s): finché non lo è, non si '
                    .'sa se il fornitore è un\'impresa collegata.',
                    implode(', ', array_slice($gruppo['unresolved'], 0, 3))
                )),
            ];
        }

        if ($condizione !== null) {
            return $base + [
                'detail' => 'Va controllato se questo acquisto rientra nei casi previsti.',
                'status' => $presente ? 'caricato' : 'da_verificare',
                'optional' => true,
                'note' => $condizione,
            ];
        }

        return null;
    }

    private function normalizzaPartitaIva(?string $valore): ?string
    {
        $pulita = strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', (string) $valore));
        $pulita = (string) preg_replace('/^IT/', '', $pulita);

        return $pulita === '' ? null : $pulita;
    }

    /**
     * @return array<string, mixed>
     */
    private function passoFatture(Procurement $acquisto): array
    {
        $attese = $acquisto->invoicing_mode->expectedInvoiceCount();
        $presenti = $acquisto->expenses()->where('status', '!=', ExpenseStatus::Scartata->value)->count();

        $fatturato = $acquisto->invoicedAmount();
        $residuo = $acquisto->remainingToInvoice();

        $stato = match (true) {
            $presenti === 0 => 'mancante',
            $acquisto->isFullyInvoiced() => 'caricato',
            default => 'da_verificare',
        };

        /*
         * Il confronto con il contrattuale, in chiaro.
         *
         * È il caso della riunione: 500.000 contrattuali, 30.000 fatturati.
         * Il ciclo resta aperto con 470.000 da fatturare, e NON è un errore -
         * è un acconto. Dirlo con i numeri evita che qualcuno «sistemi» un
         * dossier che sta andando come deve.
         */
        $nota = match (true) {
            $acquisto->contract_amount === null => 'Importo contrattuale non indicato: '
                .'senza, non si può dire se manca una fattura.',
            $residuo !== null && $residuo > 0.009 => sprintf(
                'Fatturati %s € su %s €: restano %s € da fatturare.',
                number_format($fatturato, 2, ',', '.'),
                number_format((float) $acquisto->contract_amount, 2, ',', '.'),
                number_format($residuo, 2, ',', '.')
            ),
            $residuo !== null && $residuo < -0.009 => sprintf(
                'ATTENZIONE: fatturati %s € contro %s € contrattuali, %s € in più.',
                number_format($fatturato, 2, ',', '.'),
                number_format((float) $acquisto->contract_amount, 2, ',', '.'),
                number_format(abs($residuo), 2, ',', '.')
            ),
            default => null,
        };

        $codici = $acquisto->application === null ? [] : $acquisto->expenses
            ->flatMap(fn (Expense $fattura): array => array_map(
                fn (array $p): string => sprintf('Fattura %s: %s', $fattura->invoice_number ?? '(senza numero)', $p['text']),
                app(InvoiceCodeCheck::class)->problems($fattura, $acquisto->application)
            ))->all();

        if ($codici !== []) {
            $nota = trim($nota.' '.implode(' ', $codici));
        }

        return [
            'key' => 'fatture',
            'label' => 'Fatture',
            'detail' => sprintf(
                'Modalità: %s.%s',
                $acquisto->invoicing_mode->label(),
                $attese === null ? '' : sprintf(' Attese: %d.', $attese)
            ),
            'status' => $stato,
            'roles' => array_map(fn ($r) => $r->value, ProcurementDocumentRole::invoiceRoles()),
            'count' => $presenti,
            'note' => $nota,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function passoConsegna(Procurement $acquisto): array
    {
        /*
         * La consegna si prova solo per i beni fisici.
         *
         * `non_applicabile` con il motivo, non «mancante»: un servizio non ha
         * niente da consegnare, e chiedergli il DDT insegnerebbe a ignorare il
         * passo. La fattura accompagnatoria SOSTITUISCE il DDT: pretenderli
         * entrambi farebbe risultare incompleto un acquisto in regola.
         */
        if (! $acquisto->nature->requiresDeliveryProof()) {
            return [
                'key' => 'consegna',
                'label' => 'Prova di consegna',
                'detail' => 'DDT o fattura accompagnatoria.',
                'status' => 'non_applicabile',
                'roles' => [],
                'note' => sprintf(
                    'Non richiesta: la spesa è di natura «%s», e non c\'è nessuna consegna da provare.',
                    $acquisto->nature->label()
                ),
            ];
        }

        return [
            'key' => 'consegna',
            'label' => 'Prova di consegna',
            'detail' => 'DDT, oppure fattura accompagnatoria che lo sostituisce.',
            'status' => $acquisto->hasRole(ProcurementDocumentRole::deliveryRoles())
                ? 'caricato'
                : 'mancante',
            'roles' => array_map(fn ($r) => $r->value, ProcurementDocumentRole::deliveryRoles()),
            'note' => null,
        ];
    }

    /**
     * Le date dei documenti rispettano l'effetto incentivazione?
     *
     * Sta nella checklist e non in un controllo a parte perche' e' una
     * condizione per chiudere il dossier: un avviso in un'altra pagina si
     * legge dopo, e «dopo» qui vuol dire a domanda presentata.
     *
     * @return array<string, mixed>
     */
    private function passoIncentivazione(Procurement $acquisto): array
    {
        $esito = $this->incentive->check($acquisto);

        return [
            'key' => 'effetto_incentivazione',
            'label' => "Date coerenti con l'effetto incentivazione",
            'detail' => "Il preventivo puo' essere anteriore alla domanda; accettazione, "
                .'contratto, fatture, DDT e pagamenti no.',

            /*
             * Tre esiti e non due: «non controllato» non e' «a posto».
             *
             * Senza la data della domanda il controllo non si fa, e dirlo
             * «caricato» farebbe credere verificata una pratica che non lo e'.
             */
            'status' => match (true) {
                $esito['checked'] === false => 'da_verificare',
                $esito['problems'] !== [] => 'mancante',
                default => 'caricato',
            },
            'roles' => [],
            'note' => $esito['message'],
            'problems' => $esito['problems'],

            /*
             * Blocca solo quando c'e' un problema vero.
             *
             * Un controllo NON ESEGUITO - perche' manca la data della domanda -
             * non si puo' pretendere: bloccherebbe ogni dossier di ogni
             * pratica non ancora presentata, cioe' esattamente quelle su cui
             * si sta lavorando. Resta nell'elenco di «cosa manca», che e' dove
             * serve che si veda.
             */
            'blocks' => $esito['blocks_completion'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function passoPagamento(Procurement $acquisto): array
    {
        $fatture = $acquisto->expenses()->where('status', '!=', ExpenseStatus::Scartata->value)->count();

        if ($fatture === 0) {
            return [
                'key' => 'pagamento',
                'label' => 'Pagamento eseguito',
                'detail' => 'Per ogni fattura, la prova del pagamento eseguito.',
                'status' => 'mancante',
                'roles' => [ProcurementDocumentRole::ContabileBonifico->value],
                'note' => 'Non c\'è ancora nessuna fattura da pagare.',
            ];
        }

        $daPagare = $acquisto->remainingToPay();

        return [
            'key' => 'pagamento',
            'label' => 'Pagamento eseguito',
            'detail' => 'Per ogni fattura, la prova del pagamento eseguito con CRO/TRN.',
            'status' => match (true) {
                $acquisto->paidAmount() <= 0.009 => 'mancante',
                $daPagare > 0.009 => 'da_verificare',
                default => 'caricato',
            },
            'roles' => [ProcurementDocumentRole::ContabileBonifico->value],
            'note' => $daPagare > 0.009
                ? sprintf(
                    'Pagati %s € sulle fatture IVA inclusa: restano %s € da pagare.',
                    number_format($acquisto->paidAmount(), 2, ',', '.'),
                    number_format($daPagare, 2, ',', '.')
                )
                : null,
        ];
    }

    // ------------------------------------------------------------------
    // Lo stato, calcolato
    // ------------------------------------------------------------------

    /**
     * Ricalcola lo stato dai fatti e lo salva.
     *
     * `rendicontato` non si tocca: è uno stato che dipende da un atto esterno
     * (il riepilogo è stato inviato all'ente), e ricalcolarlo lo
     * cancellerebbe al primo documento aggiunto dopo l'invio.
     */
    public function refreshStatus(Procurement $acquisto): ProcurementStatus
    {
        if ($acquisto->status === ProcurementStatus::Rendicontato) {
            return ProcurementStatus::Rendicontato;
        }

        $nuovo = $this->computeStatus($acquisto);

        if ($nuovo !== $acquisto->status) {
            $acquisto->update(['status' => $nuovo]);
        }

        return $nuovo;
    }

    public function computeStatus(Procurement $acquisto): ProcurementStatus
    {
        $documenti = $acquisto->documents()->count();
        $fatture = $acquisto->expenses()->where('status', '!=', ExpenseStatus::Scartata->value)->count();

        if ($documenti === 0 && $fatture === 0) {
            return ProcurementStatus::Aperto;
        }

        $pagatoTutto = $acquisto->isFullyPaid();
        $fatturatoTutto = $acquisto->isFullyInvoiced();

        /*
         * «Completo» pretende i documenti obbligatori E il pagamento integrale.
         *
         * Nessuna delle due basta: un acquisto pagato al 90% con le carte a
         * posto si rendiconterebbe per una cifra che non è stata spesa, uno
         * pagato al 100% senza il DDT non si dimostra.
         */
        if ($pagatoTutto && $fatturatoTutto && $this->mandatoryStepsSatisfied($acquisto)) {
            return ProcurementStatus::Completo;
        }

        if ($pagatoTutto && $fatturatoTutto) {
            return ProcurementStatus::PagatoIntegralmente;
        }

        /*
         * Finche' c'e' da FATTURARE, lo stadio e' «documentazione in corso».
         *
         * L'acconto da 30.000 su 500.000 e' pagato per intero rispetto alle
         * fatture che esistono, e dirlo «pagato integralmente» farebbe sembrare
         * chiusa una spesa a cui mancano 470.000 - che e' esattamente
         * l'equivoco che questo livello doveva togliere. «Pagamenti parziali»
         * descrive le fatture pagate a meta', e si usa solo quando tutto il
         * contrattuale e' stato fatturato.
         */
        if (! $fatturatoTutto) {
            return ProcurementStatus::DocumentazioneInCorso;
        }

        if ($acquisto->paidAmount() > 0.009) {
            return ProcurementStatus::PagamentiParziali;
        }

        return ProcurementStatus::DocumentazioneInCorso;
    }

    /**
     * Tutti i passi obbligatori sono soddisfatti?
     *
     * I passi marcati `optional` non contano, e `non_applicabile` conta come
     * soddisfatto: è una risposta, non un buco.
     */
    public function mandatoryStepsSatisfied(Procurement $acquisto): bool
    {
        foreach ($this->checklist($acquisto) as $passo) {
            if (($passo['optional'] ?? false) === true) {
                continue;
            }

            /*
             * Un passo puo' dichiarare di non bloccare.
             *
             * Serve al controllo delle date: quando non e' stato eseguito non
             * si puo' pretendere, ma resta scritto fra le cose da sistemare.
             * Confondere «non verificato» con «verificato» e' il modo in cui
             * un controllo diventa decorativo.
             */
            if (($passo['blocks'] ?? true) === false) {
                continue;
            }

            if (! in_array($passo['status'], ['caricato', 'verificato', 'non_applicabile'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Che cosa manca, in parole, per chi deve chiudere il dossier.
     *
     * @return array<int, string>
     */
    public function missingSteps(Procurement $acquisto): array
    {
        $mancanti = [];

        foreach ($this->checklist($acquisto) as $passo) {
            if (($passo['optional'] ?? false) === true) {
                continue;
            }

            if (in_array($passo['status'], ['mancante', 'da_verificare'], true)) {
                $mancanti[] = $passo['note'] ?? $passo['label'];
            }
        }

        return $mancanti;
    }

    // ------------------------------------------------------------------
    // Quanto è rendicontabile
    // ------------------------------------------------------------------

    /**
     * L'importo rendicontabile, secondo la regola del bando.
     *
     * Due regole possibili, e la differenza è tutta sulle spese pagate a metà:
     *
     * - `none` → **zero** finché non è pagata per intero;
     * - `pro_quota` → la quota pagata.
     *
     * Il default è `none`, che è il verso prudente: rendicontare una quota che
     * il bando non ammette si scopre al controllo, con la revoca di quella
     * voce. [CHIEDERE] quale vale per MiniPIA.
     *
     * @return array<string, mixed>
     */
    public function reportableAmount(Procurement $acquisto): array
    {
        /*
         * Il default e' `none`, e la riga lo dice in chiaro.
         *
         * Senza bando o senza pratica collegata non si indovina la regola:
         * `none` e' il verso prudente, perche' rendicontare una quota che il
         * bando non ammette si scopre al controllo, con la revoca di quella
         * voce.
         */
        $programma = $acquisto->application?->program;

        $regola = $programma === null
            ? 'none'
            : (string) $programma->partial_payment_reporting;

        $pagato = $acquisto->paidAmount();
        $fatturato = $acquisto->invoicedAmount();

        if ($acquisto->isFullyPaid() && $acquisto->isFullyInvoiced()) {
            return [
                'rule' => $regola,
                'amount' => round($fatturato, 2),
                'note' => null,
            ];
        }

        if ($regola === 'pro_quota') {
            /*
             * La quota pagata, riportata sull'imponibile.
             *
             * Il bonifico comprende l'IVA, e l'IVA non è una spesa
             * rendicontabile: 6.100 € pagati su una fattura da 12.200 €
             * (10.000 + IVA) sono metà fattura, cioè 5.000 € di imponibile,
             * non 6.100. Senza un totale noto si prende il pagato, al più
             * l'imponibile.
             */
            $fatturatoTotale = $acquisto->invoicedTotalAmount();
            $quota = $fatturatoTotale > 0.009
                ? $pagato * $fatturato / $fatturatoTotale
                : $pagato;
            $quota = round(min($quota, $fatturato), 2);

            return [
                'rule' => 'pro_quota',
                'amount' => $quota,
                'note' => sprintf(
                    'Spesa non chiusa: si rendiconta la quota pagata, %s € di imponibile '
                    .'su %s € bonificati IVA inclusa. La regola del bando è «pro quota».',
                    number_format($quota, 2, ',', '.'),
                    number_format($pagato, 2, ',', '.')
                ),
            ];
        }

        return [
            'rule' => 'none',
            'amount' => 0.0,
            'note' => sprintf(
                'Spesa non pagata per intero: con la regola «%s» non è ancora rendicontabile. '
                .'Pagati %s € sulle fatture IVA inclusa.',
                $regola,
                number_format($pagato, 2, ',', '.')
            ),
        ];
    }

    /**
     * Il quadro di un acquisto, pronto per l'interfaccia.
     *
     * @return array<string, mixed>
     */
    public function summary(Procurement $acquisto): array
    {
        /*
         * Il riepilogo RICALCOLA lo stato invece di leggere la colonna.
         *
         * La colonna esiste per filtrare e indicizzare, ma la verita' sono i
         * documenti e i pagamenti: una fattura inserita da un'altra parte del
         * sistema non passa da qui, e la colonna resterebbe indietro. Un
         * dossier che si apre dicendo «aperto» mentre le fatture ci sono
         * insegna a non guardare quella riga.
         */
        $this->refreshStatus($acquisto);

        return [
            'id' => $acquisto->id,
            'description' => $acquisto->description,
            'supplier' => $acquisto->supplier?->name,
            'subcategory' => $acquisto->subcategory?->name,
            'nature' => $acquisto->nature->value,
            'nature_label' => $acquisto->nature->label(),
            'invoicing_mode' => $acquisto->invoicing_mode->value,
            'invoicing_mode_label' => $acquisto->invoicing_mode->label(),
            'status' => $acquisto->status->value,
            'status_label' => $acquisto->status->label(),
            'is_open' => $acquisto->status->isOpen(),
            'is_reportable' => $acquisto->status->isReportable(),

            'amounts' => [
                'contract' => $acquisto->contract_amount,
                'invoiced' => round($acquisto->invoicedAmount(), 2),
                'paid' => round($acquisto->paidAmount(), 2),
                'remaining_to_invoice' => $acquisto->remainingToInvoice(),
                'remaining_to_pay' => $acquisto->remainingToPay(),
            ],

            'reportable' => $this->reportableAmount($acquisto),
            'checklist' => $this->checklist($acquisto),
            'missing' => $this->missingSteps($acquisto),
        ];
    }
}
