<?php

namespace App\Services\Grants;

use App\Models\ClientDocument;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\Procurement;
use App\Models\SupplierRelease;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Le liberatorie dei fornitori.
 *
 * Il link monouso, e perché non un'utenza
 * ---------------------------------------
 * Il fornitore non è un utente della piattaforma e non deve diventarlo:
 * un'utenza in più è una cosa da creare, disattivare e ricordare, per una
 * persona che carica un file una volta nella vita.
 *
 * Il token apre **una sola pagina** — quel caricamento — e non mostra la
 * pratica, né l'importo del contributo, né gli altri documenti. Il fornitore ha
 * diritto di sapere che gli si chiede una liberatoria su una sua fattura, non
 * quanto l'impresa prende di agevolazione.
 *
 * Si chiude al primo uso: un link che resta valido dopo l'uso gira nelle email
 * del fornitore per mesi, e un indirizzo email non è un posto sicuro.
 *
 * Due documenti, e non si confondono
 * ----------------------------------
 * Il **facsimile** lo manda lo studio; la **liberatoria firmata** torna dal
 * fornitore. Marcare «ricevuta» il facsimile farebbe risultare completo un
 * dossier con un documento scritto da noi.
 */
class SupplierReleaseService
{
    /** Quanto dura il link, in giorni. */
    private const GIORNI_VALIDITA = 30;

    /**
     * Apre la richiesta di liberatoria per un acquisto.
     */
    public function open(Procurement $acquisto, ?User $attore = null): SupplierRelease
    {
        $esistente = SupplierRelease::query()
            ->where('procurement_id', $acquisto->id)
            ->first();

        if ($esistente !== null) {
            return $esistente;
        }

        return SupplierRelease::query()->create([
            'procurement_id' => $acquisto->id,
            'supplier_id' => $acquisto->supplier_id,
            'status' => SupplierRelease::STATUS_REQUESTED,
            'created_by' => $attore?->id,
        ]);
    }

    /**
     * I dati con cui si precompila il facsimile.
     *
     * Non genera il documento: restituisce i valori. La generazione passa dal
     * servizio dei documenti con la carta intestata, che è già il posto dove
     * si producono i PDF — e averne due produrrebbe due intestazioni diverse.
     *
     * @return array<string, mixed>
     */
    public function facsimileData(SupplierRelease $liberatoria): array
    {
        $acquisto = $liberatoria->procurement;

        if ($acquisto === null) {
            throw new RuntimeException('La liberatoria non è collegata a nessun acquisto.');
        }

        $pratica = $acquisto->application;
        $cliente = $pratica?->client;

        /*
         * I pagamenti respinti non entrano nel facsimile.
         *
         * La liberatoria dichiara di aver INCASSATO: elencare un bonifico che
         * lo studio ha respinto (ordinante sbagliato, importo diverso) farebbe
         * firmare al fornitore la ricevuta di un pagamento che non vale.
         */
        $fatture = $acquisto->expenses()
            ->with(['payments' => fn ($q) => $q->where('verification_status', '!=', ExpensePayment::VERIFICATION_REJECTED)])
            ->get();

        return [
            'company' => [
                'name' => $cliente?->company_name,
                'vat_number' => $cliente?->vat_number,
            ],
            'supplier' => [
                'name' => $liberatoria->supplier === null
                    ? $acquisto->supplier?->name
                    : $liberatoria->supplier->name,
                'vat_number' => $liberatoria->supplier === null
                    ? $acquisto->supplier?->vat_number
                    : $liberatoria->supplier->vat_number,
            ],
            'procurement' => [
                'description' => $acquisto->description,
                'contract_amount' => $acquisto->contract_amount,
            ],

            /*
             * Le fatture e i pagamenti, uno per uno.
             *
             * Una liberatoria che dica «per le fatture emesse» senza numeri
             * non prova niente: il fornitore deve dichiarare di aver
             * incassato QUELLE fatture, e l'ente confronta i numeri.
             */
            'invoices' => $fatture->map(fn ($f): array => [
                'number' => $f->invoice_number,
                'date' => $f->invoice_date?->format('d/m/Y'),
                'taxable_amount' => (float) $f->taxable_amount,
                'total_amount' => (float) $f->total_amount,
                'payments' => $f->payments->map(fn ($p): array => [
                    'paid_at' => $p->paid_at->format('d/m/Y'),
                    'amount' => (float) $p->amount,
                    'reference' => $p->bank_reference,
                ])->values()->all(),
            ])->values()->all(),

            /*
             * Il modello del bando, se c'è.
             *
             * Nullo = si usa il testo predefinito. [CHIEDERE] i facsimili per
             * bando: un modello generico va bene come punto di partenza, ma
             * se un Avviso ne impone uno, quello vince.
             */
            'template' => $pratica?->program?->supplier_release_template,

            'missing' => $this->datiMancanti($liberatoria, $fatture),
        ];
    }

    /**
     * Che cosa manca per poter precompilare il facsimile.
     *
     * Un facsimile con i campi vuoti è peggio di nessun facsimile: il
     * fornitore lo firma così com'è, e la liberatoria torna con «importo
     * ______» — che non dimostra niente e va rifatta.
     *
     * @param  Collection<int, Expense>  $fatture
     * @return array<int, string>
     */
    private function datiMancanti(SupplierRelease $liberatoria, $fatture): array
    {
        $mancanti = [];

        $acquisto = $liberatoria->procurement;

        if ($liberatoria->supplier_id === null && $acquisto?->supplier_id === null) {
            $mancanti[] = 'il fornitore non è indicato sull\'acquisto';
        }

        if ($fatture->isEmpty()) {
            $mancanti[] = 'non c\'è nessuna fattura: la liberatoria si riferisce a fatture precise';
        }

        $senzaPagamento = $fatture->filter(fn ($f): bool => $f->payments->isEmpty())->count();

        if ($senzaPagamento > 0) {
            $mancanti[] = sprintf(
                '%d fattur%s senza pagamenti registrati: la liberatoria dichiara di aver '
                .'INCASSATO, quindi serve il bonifico',
                $senzaPagamento,
                $senzaPagamento === 1 ? 'a' : 'e'
            );
        }

        return $mancanti;
    }

    /**
     * Genera il link di caricamento monouso.
     *
     * Il token è casuale e lungo: un token prevedibile permetterebbe di
     * aprire il caricamento di un'altra liberatoria, e quella pagina accetta
     * un file.
     */
    public function issueUploadLink(
        SupplierRelease $liberatoria,
        ?int $giorni = null,
    ): SupplierRelease {
        $liberatoria->update([
            'upload_token' => Str::random(64),
            'upload_token_expires_at' => Carbon::now()->addDays($giorni ?? self::GIORNI_VALIDITA),

            /*
             * Il nuovo link azzera l'uso del precedente.
             *
             * Serve per il caso «il fornitore ha caricato il file sbagliato»:
             * senza, il secondo link resterebbe chiuso dall'uso del primo e
             * nessuno capirebbe perché.
             */
            'upload_token_used_at' => null,
        ]);

        return $liberatoria->refresh();
    }

    /**
     * Registra l'invio al fornitore.
     */
    public function markSent(
        SupplierRelease $liberatoria,
        string $email,
        ?int $facsimileDocumentId = null,
    ): SupplierRelease {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException(sprintf('«%s» non è un indirizzo email valido.', $email));
        }

        $liberatoria->update([
            'status' => SupplierRelease::STATUS_SENT,
            'sent_to_email' => $email,
            'sent_at' => Carbon::now(),
            'facsimile_document_id' => $facsimileDocumentId ?? $liberatoria->facsimile_document_id,
        ]);

        return $liberatoria->refresh();
    }

    /**
     * Registra la liberatoria firmata che torna dal fornitore.
     *
     * Chiude il token: un link che resta valido dopo l'uso gira nelle email
     * del fornitore per mesi.
     */
    public function receive(
        SupplierRelease $liberatoria,
        ClientDocument $firmata,
        bool $daLink = false,
    ): SupplierRelease {
        /*
         * Il facsimile non diventa la liberatoria.
         *
         * Se il documento che arriva è lo stesso che abbiamo mandato, il
         * dossier risulterebbe completo con un documento scritto da noi.
         */
        if ($liberatoria->facsimile_document_id !== null
            && (int) $liberatoria->facsimile_document_id === (int) $firmata->id) {
            throw new RuntimeException(
                'Questo è il facsimile che abbiamo mandato noi, non la liberatoria firmata '
                .'dal fornitore.'
            );
        }

        $liberatoria->update([
            'status' => SupplierRelease::STATUS_RECEIVED,
            'signed_document_id' => $firmata->id,
            'received_at' => Carbon::now(),
            'upload_token_used_at' => $daLink ? Carbon::now() : $liberatoria->upload_token_used_at,
        ]);

        return $liberatoria->refresh();
    }

    /**
     * Verifica la liberatoria ricevuta.
     */
    public function verify(SupplierRelease $liberatoria, User $attore): SupplierRelease
    {
        if ($liberatoria->signed_document_id === null) {
            throw new RuntimeException(
                'Non c\'è nessuna liberatoria firmata da verificare: è arrivata solo la '
                .'richiesta.'
            );
        }

        $liberatoria->update([
            'status' => SupplierRelease::STATUS_VERIFIED,
            'verified_by' => $attore->id,
            'verified_at' => Carbon::now(),
        ]);

        return $liberatoria->refresh();
    }

    public function reject(SupplierRelease $liberatoria, User $attore, string $motivo): SupplierRelease
    {
        if (trim($motivo) === '') {
            throw new RuntimeException(
                'Serve il motivo del rifiuto: il fornitore deve sapere che cosa correggere, '
                .'altrimenti rimanda lo stesso file.'
            );
        }

        $liberatoria->update([
            'status' => SupplierRelease::STATUS_REJECTED,
            'notes' => $motivo,
            'verified_by' => $attore->id,
            'verified_at' => Carbon::now(),
        ]);

        return $liberatoria->refresh();
    }

    /**
     * La liberatoria è obbligatoria su questo acquisto?
     *
     * Tre esiti: sì, no, **non si sa**. Il terzo è il caso in cui nessuno ha
     * letto l'Avviso, e la liberatoria resta consigliata senza bloccare: un
     * `true` predefinito bloccherebbe acquisti che il bando considera a posto,
     * un `false` affermerebbe che non serve su una regola non verificata.
     *
     * @return array<string, mixed>
     */
    public function requirement(Procurement $acquisto): array
    {
        $richiesta = $acquisto->application?->program?->requires_supplier_release;

        return match ($richiesta) {
            true => [
                'required' => true,
                'known' => true,
                'message' => 'Questo bando pretende la liberatoria del fornitore.',
            ],
            false => [
                'required' => false,
                'known' => true,
                'message' => 'Questo bando non pretende la liberatoria: resta una buona prassi.',
            ],
            default => [
                'required' => false,
                'known' => false,
                'message' => 'Il bando non dichiara se la liberatoria è obbligatoria: va letto '
                    .'nell\'Avviso. Nel frattempo è consigliata e non blocca il completamento.',
            ],
        };
    }
}
