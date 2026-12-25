<?php

namespace App\Services\Grants;

use App\Enums\AuditAction;
use App\Enums\ExpenseStatus;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\GrantReport;
use App\Models\GrantReportTemplate;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\SafeFormulaValueBinder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use ZipArchive;

/**
 * Rendicontazione assistita.
 *
 * La compilazione dei moduli dell'ente — i portali regionali — resta manuale:
 * sono form web che cambiano ogni anno e non espongono un'interfaccia. Questa
 * classe prepara i DATI e i FILE nel formato richiesto, che è il lavoro che
 * altrimenti si fa a mano la sera prima della scadenza.
 *
 * Tre scelte che evitano errori difficili da recuperare:
 *
 * 1. **Solo le spese confermate entrano in un SAL.** Una spesa in verifica
 *    potrebbe essere scartata, e averla già dichiarata all'ente obbligherebbe
 *    a una comunicazione di rettifica.
 *
 * 2. **Una spesa non si rendiconta due volte per lo stesso importo.** Il
 *    residuo rendicontabile è imponibile ammissibile meno quanto già
 *    rendicontato su altri SAL: dichiarare due volte la stessa fattura è il
 *    modo più rapido per far decadere l'intera pratica.
 *
 * 3. **Gli allegati prendono il nome che l'ente pretende.** La convenzione sta
 *    sul modello di export: rinominare ottanta file a mano perché erano
 *    sbagliati è il lavoro che questa classe esiste per non far fare.
 */
class GrantReportService
{
    public function __construct(
        private readonly CompassService $compass,
        private readonly AuditLogger $audit,
        private readonly SpendingSummary $spending,
    ) {}

    /**
     * Prepara la bozza di un SAL con le spese rendicontabili.
     *
     * @param  array<int, int>|null  $expenseIds  se null, include tutte le rendicontabili
     */
    public function createDraft(
        GrantApplication $application,
        string $kind,
        User $actor,
        ?array $expenseIds = null,
        ?Carbon $referenceDate = null,
        ?int $templateId = null,
    ): GrantReport {
        $candidates = $this->reportableExpenses($application);

        if ($expenseIds !== null) {
            $candidates = $candidates->filter(
                fn (array $row): bool => in_array($row['expense']->id, $expenseIds, true)
            );
        }

        if ($candidates->isEmpty()) {
            throw new RuntimeException(
                'Nessuna spesa rendicontabile: servono spese confermate e non già rendicontate per intero.'
            );
        }

        return DB::transaction(function () use (
            $application, $kind, $candidates, $referenceDate, $templateId
        ): GrantReport {
            $sequence = (int) GrantReport::query()
                ->where('grant_application_id', $application->id)
                ->where('kind', $kind)
                ->max('sequence') + 1;

            $report = GrantReport::query()->create([
                'tenant_id' => $application->tenant_id ?? 'default',
                'grant_application_id' => $application->id,
                'grant_report_template_id' => $templateId,
                'kind' => $kind,
                'sequence' => $sequence,
                'reference_date' => $referenceDate ?? Carbon::today(),
                'reported_amount' => 0,
                'status' => GrantReport::STATUS_DRAFT,
            ]);

            $total = 0.0;

            foreach ($candidates as $row) {
                /** @var Expense $expense */
                $expense = $row['expense'];
                $amount = (float) $row['remaining'];

                $report->expenses()->attach($expense->id, ['reported_amount' => $amount]);
                $total += $amount;
            }

            $report->update(['reported_amount' => round($total, 2)]);

            return $report->fresh() ?? $report;
        });
    }

    /**
     * Spese che si possono ancora rendicontare, con il residuo.
     *
     * Se il bando riconosce le spese pagate in parte, di una fattura non
     * saldata si propone solo la quota pagata; il resto entra nel SAL dopo.
     *
     * @return Collection<int, array{expense: Expense, already: float, remaining: float}>
     */
    public function reportableExpenses(GrantApplication $application)
    {
        $expenses = $application->expenses()
            ->counted()
            ->whereNotNull('grant_expense_category_id')
            ->with(['category', 'supplier', 'payments'])
            ->get();
        $proQuota = $application->program?->partial_payment_reporting === 'pro_quota';

        return $expenses
            ->map(function (Expense $expense) use ($proQuota): array {
                $amount = $proQuota && $expense->totalPaid() > 0 ? $this->spending->paidShare($expense) : $expense->reportableAmount();

                // Quanto è già stato dichiarato su SAL INVIATI. Le bozze non
                // contano: una bozza si può ancora cambiare, e scalarla
                // renderebbe invisibili spese ancora rendicontabili.
                $already = (float) DB::table('grant_report_expenses')
                    ->join('grant_reports', 'grant_reports.id', '=', 'grant_report_expenses.grant_report_id')
                    ->where('grant_report_expenses.expense_id', $expense->id)
                    ->where('grant_reports.status', GrantReport::STATUS_SUBMITTED)
                    ->sum('grant_report_expenses.reported_amount');

                return [
                    'expense' => $expense,
                    'already' => round($already, 2),
                    'remaining' => round(max(0.0, $amount - $already), 2),
                ];
            })
            // Una spesa già rendicontata per intero non si ripropone:
            // dichiararla due volte è il modo più rapido per far decadere
            // l'intera pratica.
            ->filter(fn (array $row): bool => round($row['remaining'], 2) > 0)
            ->values();
    }

    /**
     * Quadro riepilogativo del SAL.
     *
     * @return array<string, mixed>
     */
    public function summary(GrantReport $report): array
    {
        $report->loadMissing([
            'expenses.category',
            'expenses.supplier',
            'expenses.payments',
            'application.program',
        ]);

        $byCategory = [];
        $unpaid = [];

        foreach ($report->expenses as $expense) {
            $code = $expense->category->code ?? 'SENZA';

            if (! isset($byCategory[$code])) {
                $byCategory[$code] = [
                    'code' => $code,
                    'name' => $expense->category->name ?? 'Senza capitolo',
                    'reported' => 0.0,
                    'count' => 0,
                ];
            }

            $amount = (float) ($expense->pivot->reported_amount ?? 0);
            $byCategory[$code]['reported'] += $amount;
            $byCategory[$code]['count']++;

            // Una fattura non pagata non si rendiconta: l'ente la rifiuta.
            // Si segnala PRIMA di generare i file, non dopo l'invio.
            if (! $expense->isFullyPaid()) {
                $unpaid[] = [
                    'expense_id' => $expense->id,
                    'invoice_number' => $expense->invoice_number,
                    'supplier_name' => $expense->supplier?->name,
                    'missing' => round($expense->total_amount - $expense->totalPaid(), 2),
                ];
            }
        }

        foreach ($byCategory as $code => $row) {
            $byCategory[$code]['reported'] = round($row['reported'], 2);
        }

        $application = $report->application;
        $compass = $application === null ? null : $this->compass->forApplication($application);

        return [
            'by_category' => array_values($byCategory),
            'total_reported' => round((float) $report->expenses->sum(
                fn (Expense $expense): float => (float) ($expense->pivot->reported_amount ?? 0)
            ), 2),
            'expense_count' => $report->expenses->count(),
            'unpaid' => $unpaid,
            'payments_count' => $report->expenses->sum(fn (Expense $expense): int => $expense->payments->count()),

            // Il confronto con il piano: è la domanda che l'ente fa sempre.
            'planned_total' => $compass['totals']['planned'] ?? null,
            'confirmed_total' => $compass['totals']['confirmed'] ?? null,
            'rule_violations' => $compass === null
                ? []
                : array_values(array_filter(
                    $compass['rules'],
                    fn (array $rule): bool => ! $rule['satisfied']
                )),
        ];
    }

    /**
     * Genera i file del SAL e li salva sul disco privato.
     *
     * Produce un foglio di calcolo con il quadro spese e uno ZIP con gli
     * allegati nominati secondo la convenzione del modello.
     *
     * @return array<int, array<string, mixed>>
     */
    public function generateFiles(GrantReport $report, User $actor): array
    {
        if ($report->isFrozen()) {
            throw new RuntimeException(
                'Il SAL è già stato inviato all\'ente: rigenerare i file produrrebbe documenti '
                .'diversi da quelli consegnati.'
            );
        }

        $report->loadMissing(['expenses.category', 'expenses.supplier', 'expenses.payments', 'application', 'template']);

        $disk = (string) config('finanza.documents.disk', 'local');
        $prefix = trim((string) config('finanza.documents.path_prefix', 'private/clients'), '/');
        $application = $report->application;

        if ($application === null) {
            throw new RuntimeException('SAL senza pratica collegata.');
        }

        $directory = sprintf(
            '%s/%d/rendicontazioni/%d',
            $prefix,
            $application->client_id,
            $report->id
        );

        $files = [];

        $sheetPath = $this->writeSpreadsheet($report, $disk, $directory);
        $files[] = [
            'kind' => 'quadro_spese',
            'label' => 'Quadro spese per capitolo',
            'disk' => $disk,
            'path' => $sheetPath,
            'filename' => basename($sheetPath),
        ];

        $zipPath = $this->writeAttachmentsZip($report, $disk, $directory);

        if ($zipPath !== null) {
            $files[] = [
                'kind' => 'allegati',
                'label' => 'Allegati nominati secondo la convenzione',
                'disk' => $disk,
                'path' => $zipPath,
                'filename' => basename($zipPath),
            ];
        }

        $report->update([
            'generated_files' => $files,
            'generated_by' => $actor->id,
            'generated_at' => Carbon::now(),
            'status' => GrantReport::STATUS_GENERATED,
        ]);

        return $files;
    }

    /**
     * Dichiara inviato il SAL.
     *
     * Da qui le spese incluse passano a `rendicontata` e non si modificano
     * più: quello che l'ente ha ricevuto deve restare ricostruibile.
     */
    public function markSubmitted(GrantReport $report, User $actor, ?Carbon $submittedAt = null): GrantReport
    {
        if ($report->status === GrantReport::STATUS_DRAFT) {
            throw new RuntimeException(
                'Genera prima i file: un SAL dichiarato inviato senza documenti non è ricostruibile.'
            );
        }

        return DB::transaction(function () use ($report, $actor, $submittedAt): GrantReport {
            $report->update([
                'status' => GrantReport::STATUS_SUBMITTED,
                'submitted_at' => $submittedAt ?? Carbon::today(),
            ]);

            // Le spese coperte per intero passano a «rendicontata». Quelle
            // coperte in parte restano confermate: il residuo può ancora
            // entrare in un SAL successivo.
            foreach ($report->expenses as $expense) {
                $reported = (float) DB::table('grant_report_expenses')
                    ->join('grant_reports', 'grant_reports.id', '=', 'grant_report_expenses.grant_report_id')
                    ->where('grant_report_expenses.expense_id', $expense->id)
                    ->where('grant_reports.status', GrantReport::STATUS_SUBMITTED)
                    ->sum('grant_report_expenses.reported_amount');

                if ($reported >= $expense->reportableAmount() - 0.009) {
                    $expense->update(['status' => ExpenseStatus::Rendicontata]);
                }
            }

            // Dichiarare inviato un SAL e' l'atto che congela le spese:
            // resta scritto chi l'ha compiuto.
            $this->audit->log(
                action: AuditAction::GrantReportSubmitted,
                subject: $report,
                meta: [
                    'kind' => $report->kind,
                    'sequence' => $report->sequence,
                    'reported_amount' => $report->reported_amount,
                    'expense_count' => $report->expenses->count(),
                ],
                actor: $actor,
                clientId: $report->application?->client_id,
            );

            return $report->fresh() ?? $report;
        });
    }

    /**
     * Rimuove una bozza.
     *
     * Solo le bozze e i SAL generati ma non inviati: un SAL consegnato
     * all'ente è un documento della pratica.
     */
    public function discard(GrantReport $report): void
    {
        if ($report->isFrozen()) {
            throw new RuntimeException(
                'Il SAL è stato inviato all\'ente: non si elimina. Se è stato ritirato, '
                .'annotalo nelle note.'
            );
        }

        $report->delete();
    }

    /**
     * Foglio di calcolo con il quadro spese.
     */
    private function writeSpreadsheet(GrantReport $report, string $disk, string $directory): string
    {
        $summary = $this->summary($report);
        $application = $report->application;

        // Nomi fornitore e numeri fattura vengono dagli XML caricati: un
        // valore che inizia con «=» diventerebbe una formula nel foglio
        // mandato all'ente. Il binder li scrive come testo.
        Cell::setValueBinder(new SafeFormulaValueBinder);

        try {
            $spreadsheet = new Spreadsheet;

            // --- Foglio 1: quadro per capitolo ---
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Quadro per capitolo');

            $sheet->fromArray([
                ['Pratica', $application->code ?? ''],
                ['CUP', $application->cup ?? ''],
                ['Bando', $application->program->name ?? ''],
                ['Tipo', $report->kindLabel()],
                ['Data di riferimento', $report->reference_date->format('d/m/Y')],
                [],
                ['Capitolo', 'Descrizione', 'Numero fatture', 'Importo rendicontato'],
            ], null, 'A1');

            $line = 8;

            foreach ($summary['by_category'] as $row) {
                $sheet->fromArray([[
                    $row['code'],
                    $row['name'],
                    $row['count'],
                    $row['reported'],
                ]], null, 'A'.$line);
                $line++;
            }

            $sheet->fromArray([['', 'TOTALE', $summary['expense_count'], $summary['total_reported']]], null, 'A'.($line + 1));

            // --- Foglio 2: elenco spese ---
            $details = $spreadsheet->createSheet();
            $details->setTitle('Elenco spese');

            $details->fromArray([[
                'Capitolo', 'Fornitore', 'P.IVA fornitore', 'Numero fattura', 'Data fattura',
                'Imponibile', 'IVA', 'Totale documento', 'Importo ammissibile',
                'Importo rendicontato', 'Pagata', 'Pagamenti',
            ]], null, 'A1');

            $line = 2;

            foreach ($report->expenses as $expense) {
                $details->fromArray([[
                    $expense->category?->label() ?? '',
                    $expense->supplier->name ?? '',
                    $expense->supplier->vat_number ?? '',
                    $expense->invoice_number ?? '',
                    $expense->invoice_date->format('d/m/Y') ?? '',
                    $expense->taxable_amount,
                    $expense->vat_amount,
                    $expense->total_amount,
                    $expense->reportableAmount(),
                    (float) ($expense->pivot->reported_amount ?? 0),
                    $expense->isFullyPaid() ? 'Sì' : 'No',
                    $expense->payments->count(),
                ]], null, 'A'.$line);
                $line++;
            }

            // --- Foglio 3: elenco pagamenti ---
            $payments = $spreadsheet->createSheet();
            $payments->setTitle('Elenco pagamenti');

            $payments->fromArray([[
                'Numero fattura', 'Fornitore', 'Data pagamento', 'Importo',
                'Metodo', 'Riferimento', 'Riferimento bando in causale',
            ]], null, 'A1');

            $line = 2;

            foreach ($report->expenses as $expense) {
                foreach ($expense->payments as $payment) {
                    $payments->fromArray([[
                        $expense->invoice_number ?? '',
                        $expense->supplier->name ?? '',
                        $payment->paid_at->format('d/m/Y'),
                        $payment->amount,
                        $payment->method ?? '',
                        $payment->bank_reference ?? '',
                        $payment->has_grant_reference ? 'Sì' : 'No',
                    ]], null, 'A'.$line);
                    $line++;
                }
            }

            $filename = sprintf(
                'quadro_spese_%s_%s.xlsx',
                Str::slug((string) ($application->code ?? 'pratica')),
                $report->reference_date->format('Ymd')
            );

            // PhpSpreadsheet scrive su percorso reale: serve il path del disco.
            Storage::disk($disk)->makeDirectory($directory);
            $absolute = Storage::disk($disk)->path($directory.'/'.$filename);

            $writer = new Xlsx($spreadsheet);
            $writer->save($absolute);

            return $directory.'/'.$filename;
        } finally {
            // Il binder è statico e globale: ripristinato comunque, anche se la
            // scrittura lancia, per non alterare altri fogli prodotti nella
            // stessa richiesta o nello stesso worker della coda.
            Cell::setValueBinder(new DefaultValueBinder);
        }
    }

    /**
     * ZIP degli allegati, nominati secondo la convenzione.
     */
    private function writeAttachmentsZip(GrantReport $report, string $disk, string $directory): ?string
    {
        $withFiles = $report->expenses->filter(
            fn (Expense $expense): bool => $expense->path !== null
        );

        if ($withFiles->isEmpty()) {
            return null;
        }

        $application = $report->application;

        $filename = sprintf(
            'allegati_%s_%s.zip',
            Str::slug((string) ($application->code ?? 'pratica')),
            $report->reference_date->format('Ymd')
        );

        Storage::disk($disk)->makeDirectory($directory);
        $absolute = Storage::disk($disk)->path($directory.'/'.$filename);

        $zip = new ZipArchive;

        if ($zip->open($absolute, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Non è stato possibile creare lo ZIP degli allegati.');
        }

        // La convenzione del modello vince su quella predefinita: ogni ente ne
        // pretende una sua.
        $convention = $report->template->filename_convention
            ?? (string) config('finanza.reporting.filename_convention', '{capitolo}_{fornitore}_{numero_fattura}_{data}');

        $progressive = 1;
        $used = [];

        foreach ($withFiles as $expense) {
            $sourceDisk = (string) ($expense->disk ?? $disk);

            if (! Storage::disk($sourceDisk)->exists((string) $expense->path)) {
                // Un allegato mancante non deve far fallire tutto lo ZIP:
                // meglio uno ZIP incompleto e una riga nel quadro spese che
                // nessuno ZIP alla vigilia della scadenza.
                continue;
            }

            $name = $this->applyConvention($convention, $expense, $report, $progressive);

            // Nomi duplicati: lo ZIP li sovrascriverebbe in silenzio, e
            // all'ente arriverebbero meno allegati di quelli dichiarati.
            $base = $name;
            $suffix = 2;

            while (in_array($name, $used, true)) {
                $name = $base.'_'.$suffix;
                $suffix++;
            }

            $used[] = $name;

            $extension = pathinfo((string) $expense->original_filename, PATHINFO_EXTENSION);
            $extension = $extension !== '' ? '.'.strtolower($extension) : '';

            $zip->addFromString(
                $name.$extension,
                (string) Storage::disk($sourceDisk)->get((string) $expense->path)
            );

            $progressive++;
        }

        $zip->close();

        return $directory.'/'.$filename;
    }

    /**
     * Applica la convenzione di denominazione a un allegato.
     */
    private function applyConvention(
        string $convention,
        Expense $expense,
        GrantReport $report,
        int $progressive,
    ): string {
        $replacements = [
            '{capitolo}' => $expense->category->code ?? 'SENZA',
            '{fornitore}' => Str::slug((string) ($expense->supplier->name ?? 'fornitore')),
            '{numero_fattura}' => Str::slug((string) ($expense->invoice_number ?? 'senza-numero')),
            '{data}' => $expense->invoice_date->format('Ymd') ?? '00000000',
            '{importo}' => (string) (int) round((float) ($expense->pivot->reported_amount ?? 0)),
            '{progressivo}' => str_pad((string) $progressive, 3, '0', STR_PAD_LEFT),
            '{pratica}' => Str::slug((string) ($report->application->code ?? 'pratica')),
            '{cup}' => (string) ($report->application->cup ?? ''),
        ];

        $name = str_replace(array_keys($replacements), array_values($replacements), $convention);

        // Un segnaposto inventato lascerebbe graffe nel nome del file, e
        // l'ente lo rifiuterebbe: si rimuovono.
        $name = (string) preg_replace('/\{[a-z_]+\}/', '', $name);

        // Nessun separatore di percorso nel nome: finirebbe in una
        // sottocartella dello ZIP che l'ente non si aspetta.
        $name = str_replace(['/', '\\'], '-', $name);
        $name = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $name), '_-');

        return $name !== '' ? $name : 'allegato_'.$progressive;
    }

    /**
     * Modelli di export applicabili a una pratica.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, GrantReportTemplate>
     */
    public function templatesFor(GrantApplication $application)
    {
        return GrantReportTemplate::query()
            ->forProgram($application->grant_program_id)
            ->get();
    }
}
