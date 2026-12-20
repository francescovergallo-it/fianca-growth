<?php

namespace App\Services\Grants;

use App\Enums\ProcurementDocumentRole;
use App\Enums\ProcurementStatus;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GrantApplication;
use App\Models\Procurement;
use App\Support\SafeFormulaValueBinder;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Il riepilogo per l'ente, e il foglio di quello che non ci sta ancora.
 *
 * La regola che dà il senso a tutto il resto
 * ------------------------------------------
 * Nel riepilogo entrano **solo gli acquisti completi**: tutto fatturato e
 * pagato per intero, documenti obbligatori presenti. Gli altri vanno in un
 * **foglio separato**, con il motivo per cui non ci sono.
 *
 * Perché non tutti insieme con una colonna «stato»: perché un riepilogo che
 * contiene righe non rendicontabili è un riepilogo che l'ente scarta, e lo
 * scarto arriva su tutta la rendicontazione, non su quella riga. Il foglio
 * separato dice la stessa cosa senza metterla nel documento che si invia.
 *
 * Perché il motivo, e non solo lo stato
 * -------------------------------------
 * «Documentazione in corso» non dice che fare. «Restano 470.000 € da
 * fatturare» sì. Il foglio «da completare» serve a chiudere i dossier, non a
 * contarli: senza il motivo sarebbe un elenco da riaprire uno per uno.
 */
class RegionalSummarySheet
{
    public function __construct(private readonly ProcurementService $procurements) {}

    /**
     * Le colonne predefinite, nell'ordine del brief.
     *
     * [CHIEDERE] Il modello per bando con colonne configurabili: finché non
     * c'è un modello vero da seguire, un sistema di colonne configurabili
     * resterebbe una configurazione vuota con l'aria di una funzione. Queste
     * sono le colonne minime che la riunione ha elencato.
     *
     * @var array<int, string>
     */
    private const COLONNE = [
        'Bene o servizio',
        'Categoria',
        'Fornitore',
        'P.IVA fornitore',
        'Numero fattura',
        'Data fattura',
        'Imponibile',
        'Importo rendicontato',
        'Data pagamento',
        'CRO/TRN',
        'DDT',
    ];

    /**
     * @var array<int, string>
     */
    private const COLONNE_DA_COMPLETARE = [
        'Bene o servizio',
        'Fornitore',
        'Stato',
        'Importo contrattuale',
        'Fatturato',
        'Pagato',
        'Perché non è nel riepilogo',
    ];

    /**
     * Scrive il riepilogo di una pratica.
     *
     * @return array<string, mixed>
     */
    public function write(GrantApplication $pratica, string $destinazione): array
    {
        $acquisti = Procurement::query()
            ->where('grant_application_id', $pratica->id)
            ->with([
                'supplier',
                'subcategory.category',
                'planItem.category',
                'expenses.payments',
                'expenses.supplier',
                'documents',
            ])
            ->get();

        $completi = $acquisti->filter(
            fn (Procurement $a): bool => $a->status->isReportable()
        );

        $daCompletare = $acquisti->reject(
            fn (Procurement $a): bool => $a->status->isReportable()
        );

        // Protezione dalle formule: dati fornitore/fattura dagli XML caricati.
        Cell::setValueBinder(new SafeFormulaValueBinder);

        try {
            $libro = new Spreadsheet;

            $libro->getProperties()
                ->setTitle('Riepilogo per l\'ente — '.($pratica->code ?? ('#'.$pratica->id)))
                ->setDescription(
                    'Entrano solo gli acquisti completi. Quelli non completi stanno nel foglio '
                    .'«Da completare», con il motivo: un riepilogo che contiene righe non '
                    .'rendicontabili è un riepilogo che l\'ente scarta.'
                );

            $righeScritte = $this->foglioRiepilogo($libro->getActiveSheet(), $completi);
            $this->foglioDaCompletare($libro->createSheet(), $daCompletare);

            $libro->setActiveSheetIndex(0);

            $cartella = dirname($destinazione);

            if (! is_dir($cartella) && ! mkdir($cartella, 0775, true) && ! is_dir($cartella)) {
                throw new RuntimeException("Non riesco a creare la cartella {$cartella}.");
            }

            (new Xlsx($libro))->save($destinazione);
        } finally {
            // Binder statico e globale: ripristinato comunque, anche in caso di
            // eccezione, per non lasciarlo attivo nel worker della coda.
            Cell::setValueBinder(new DefaultValueBinder);
        }

        return [
            'path' => $destinazione,
            'reported_rows' => $righeScritte,
            'reported_procurements' => $completi->count(),
            'pending_procurements' => $daCompletare->count(),

            /*
             * Il totale del riepilogo, per confrontarlo a occhio con quello
             * che si aspetta l'ente.
             *
             * Senza, un foglio con una riga in meno per un errore di filtro
             * sembrerebbe comunque giusto.
             */
            'reported_total' => round(
                $completi->sum(fn (Procurement $a): float => $a->invoicedAmount()),
                2
            ),

            'message' => $daCompletare->isEmpty()
                ? null
                : sprintf(
                    '%d acquist%s non %s nel riepilogo: sono nel foglio «Da completare» con il '
                    .'motivo.',
                    $daCompletare->count(),
                    $daCompletare->count() === 1 ? 'o' : 'i',
                    $daCompletare->count() === 1 ? 'è' : 'sono'
                ),
        ];
    }

    /**
     * @param  Collection<int, Procurement>  $acquisti
     */
    private function foglioRiepilogo(Worksheet $foglio, $acquisti): int
    {
        $foglio->setTitle('Riepilogo');
        $this->intestazione($foglio, self::COLONNE);

        $riga = 2;

        foreach ($acquisti as $acquisto) {
            /** @var Expense $fattura */
            foreach ($acquisto->expenses as $fattura) {
                $pagamenti = $fattura->payments;

                /*
                 * Una riga per fattura, non per acquisto.
                 *
                 * L'ente chiede il dettaglio dei documenti: un acquisto con
                 * acconto e saldo sono due fatture e due bonifici, e
                 * accorparli su una riga nasconderebbe proprio i numeri che
                 * l'ente confronta con i propri.
                 */
                $foglio->fromArray([
                    $acquisto->description,
                    $acquisto->planItem === null
                        ? $acquisto->subcategory?->category?->name
                        : $acquisto->planItem->category?->name,
                    $acquisto->supplier === null
                        ? $fattura->supplier?->name
                        : $acquisto->supplier->name,
                    $acquisto->supplier === null
                        ? $fattura->supplier?->vat_number
                        : $acquisto->supplier->vat_number,
                    $fattura->invoice_number,
                    $fattura->invoice_date?->format('d/m/Y'),
                    (float) $fattura->taxable_amount,
                    (float) ($fattura->eligible_amount ?? $fattura->taxable_amount),

                    // Le date e i CRO di TUTTI i bonifici della fattura: una
                    // fattura pagata in tre volte ha tre riferimenti, e
                    // scriverne uno solo renderebbe il resto non verificabile.
                    $pagamenti->map(
                        fn (ExpensePayment $p): string => $p->paid_at->format('d/m/Y')
                    )->implode(' · '),
                    $pagamenti->map(
                        fn (ExpensePayment $p): string => (string) $p->bank_reference
                    )->filter()->implode(' · '),

                    $acquisto->hasRole(ProcurementDocumentRole::Ddt) ? 'sì' : '',
                ], null, 'A'.$riga);

                $riga++;
            }
        }

        $this->larghezze($foglio, [34, 24, 28, 16, 16, 14, 14, 18, 20, 24, 8]);

        return $riga - 2;
    }

    /**
     * @param  Collection<int, Procurement>  $acquisti
     */
    private function foglioDaCompletare(Worksheet $foglio, $acquisti): void
    {
        $foglio->setTitle('Da completare');
        $this->intestazione($foglio, self::COLONNE_DA_COMPLETARE);

        $riga = 2;

        foreach ($acquisti as $acquisto) {
            $mancanti = $this->procurements->missingSteps($acquisto);

            $foglio->fromArray([
                $acquisto->description,
                $acquisto->supplier?->name,
                $acquisto->status->label(),
                $acquisto->contract_amount,
                $acquisto->invoicedAmount(),
                $acquisto->paidAmount(),

                /*
                 * Il motivo, in parole, e non lo stato.
                 *
                 * «Documentazione in corso» non dice che fare. «Restano
                 * 470.000 € da fatturare» sì: questo foglio serve a chiudere
                 * i dossier, non a contarli.
                 */
                $mancanti === []
                    ? 'Lo stato non è «completo» ma non risulta niente da fare: va guardato.'
                    : implode(' | ', $mancanti),
            ], null, 'A'.$riga);

            $riga++;
        }

        if ($riga === 2) {
            $foglio->fromArray(
                ['Nessun acquisto da completare: tutti sono entrati nel riepilogo.'],
                null,
                'A2'
            );
        }

        $this->larghezze($foglio, [34, 28, 24, 18, 16, 16, 90]);
    }

    /**
     * @param  array<int, string>  $colonne
     */
    private function intestazione(Worksheet $foglio, array $colonne): void
    {
        $foglio->fromArray($colonne, null, 'A1');

        $ultima = Coordinate::stringFromColumnIndex(count($colonne)).'1';

        $foglio->getStyle('A1:'.$ultima)->getFont()->setBold(true);
        $foglio->getStyle('A1:'.$ultima)->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB('EEF2FF');
        $foglio->getStyle('A1:'.$ultima)->getAlignment()
            ->setVertical(Alignment::VERTICAL_CENTER)
            ->setWrapText(true);

        $foglio->freezePane('A2');
    }

    /**
     * @param  array<int, int>  $larghezze
     */
    private function larghezze(Worksheet $foglio, array $larghezze): void
    {
        foreach ($larghezze as $i => $larghezza) {
            $foglio->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))
                ->setWidth($larghezza);
        }
    }

    /**
     * Che cosa entrerebbe nel riepilogo, senza scriverlo.
     *
     * Serve alla pagina: sapere **prima** quanti acquisti restano fuori evita
     * di generare un foglio, aprirlo, scoprire che manca mezza
     * rendicontazione e rifarlo.
     *
     * @return array<string, mixed>
     */
    public function preview(GrantApplication $pratica): array
    {
        $acquisti = Procurement::query()
            ->where('grant_application_id', $pratica->id)
            ->with(['supplier', 'expenses.payments', 'documents'])
            ->get();

        $completi = $acquisti->filter(fn (Procurement $a): bool => $a->status->isReportable());
        $fuori = $acquisti->reject(fn (Procurement $a): bool => $a->status->isReportable());

        return [
            'total' => $acquisti->count(),
            'reportable' => $completi->count(),
            'pending' => $fuori->count(),
            'reportable_total' => round(
                $completi->sum(fn (Procurement $a): float => $a->invoicedAmount()),
                2
            ),

            /*
             * Quanto resta fuori, in euro.
             *
             * È il numero che fa decidere se inviare adesso o aspettare: due
             * acquisti fuori su venti non sono un problema, due acquisti fuori
             * che valgono metà dell'investimento sì.
             */
            'pending_total' => round(
                $fuori->sum(fn (Procurement $a): float => $a->invoicedAmount()),
                2
            ),

            'pending_rows' => $fuori->map(fn (Procurement $a): array => [
                'id' => $a->id,
                'description' => $a->description,
                'status' => $a->status->value,
                'status_label' => $a->status->label(),
                'missing' => $this->procurements->missingSteps($a),
            ])->values()->all(),
        ];
    }

    /**
     * Marca come rendicontati gli acquisti entrati in un riepilogo inviato.
     *
     * Si fa **dopo l'invio**, non alla generazione: un foglio generato e non
     * inviato non ha rendicontato niente, e marcarlo renderebbe quegli
     * acquisti non più disponibili per il riepilogo vero.
     *
     * @return int quanti acquisti sono stati marcati
     */
    public function markReported(GrantApplication $pratica): int
    {
        return Procurement::query()
            ->where('grant_application_id', $pratica->id)
            ->where('status', ProcurementStatus::Completo->value)
            ->update(['status' => ProcurementStatus::Rendicontato->value]);
    }
}
