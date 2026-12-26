<?php

namespace App\Services\Grants;

use App\Enums\GrantApplicationStatus;
use App\Models\Client;
use App\Models\GrantProgram;
use App\Models\User;
use App\Support\ItalianNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Throwable;

/**
 * L'elenco delle pratiche già avviate, da un foglio Excel.
 *
 * Riempie le righe della pagina e non salva niente. Un'azienda o un bando che
 * non si riconosce con certezza resta da scegliere: legare una pratica
 * all'azienda «più simile» mescolerebbe i dati di due clienti.
 */
class PracticeSheet
{
    public const MAX_ROWS = 100;

    /** @var array<string, array{0: string, 1: list<string>}> campo => intestazione del modello, altri modi di scriverla */
    private const COLUMNS = [
        'client' => ['Azienda', ['ragione sociale', 'cliente', 'impresa', 'beneficiario']],
        'vat' => ['Partita IVA', ['p iva', 'piva', 'p.iva', 'p. iva', 'partita iva']],
        'program' => ['Bando', ['misura', 'avviso', 'agevolazione']],
        'status' => ['Stato', ['fase', 'stato pratica']],
        'code' => ['Codice pratica', ['codice', 'pratica', 'numero pratica']],
        'protocol_number' => ['Protocollo', ['numero protocollo', 'n protocollo']],
        'cup' => ['CUP', []],
        'submitted_at' => ['Data presentazione', ['presentata il', 'data domanda', 'data invio']],
        'granted_at' => ['Data concessione', ['concessa il', 'data ammissione']],
        'planned_investment_amount' => ['Investimento previsto', ['investimento']],
        'requested_aid_amount' => ['Agevolazione richiesta', ['contributo richiesto']],
        'granted_aid_amount' => ['Agevolazione concessa', ['contributo concesso']],
    ];

    private const DATES = ['submitted_at', 'granted_at'];

    private const MONEY = ['planned_investment_amount', 'requested_aid_amount', 'granted_aid_amount'];

    /**
     * @return array{rows: list<array<string, mixed>>, skipped: int}
     *
     * @throws RuntimeException con un motivo leggibile
     */
    public function read(string $path, User $user): array
    {
        try {
            $lines = IOFactory::load($path)->getActiveSheet()->toArray(null, true, false, false);
        } catch (Throwable) {
            throw new RuntimeException('Il file non si legge come foglio di calcolo.');
        }

        $header = null;
        $map = [];

        foreach (array_slice($lines, 0, 20, true) as $index => $line) {
            $map = $this->headerMap($line);

            if (isset($map['program']) && (isset($map['client']) || isset($map['vat']))) {
                $header = $index;

                break;
            }
        }

        if ($header === null) {
            throw new RuntimeException('Nel foglio non trovo le colonne «Azienda» e «Bando»: scarica il modello e usa quelle intestazioni.');
        }

        $clients = Client::query()->visibleTo($user)->get(['id', 'company_name', 'vat_number'])->toBase();
        $programs = GrantProgram::query()->where('is_active', true)->get(['id', 'name', 'code', 'edition'])->toBase();
        $rows = [];

        foreach (array_slice($lines, $header + 1) as $line) {
            $raw = array_map(fn (int $column): string => trim((string) ($line[$column] ?? '')), $map);

            if (implode('', $raw) !== '') {
                $rows[] = $this->row($raw, $clients, $programs);
            }
        }

        if ($rows === []) {
            throw new RuntimeException('Sotto le intestazioni non c\'è nessuna riga.');
        }

        return ['rows' => array_slice($rows, 0, self::MAX_ROWS), 'skipped' => max(0, count($rows) - self::MAX_ROWS)];
    }

    /** Il modello da compilare, con gli stati, i bandi e le aziende da ricopiare. */
    public function writeTemplate(string $path, User $user): void
    {
        $book = new Spreadsheet;
        $this->fill($book, 'Pratiche', [array_column(self::COLUMNS, 0)], true);
        $this->fill($book, 'Stati', [['Stato'], ...array_map(fn (GrantApplicationStatus $s): array => [$s->label()], GrantApplicationStatus::registrable())]);
        $this->fill($book, 'Bandi', [['Bando'], ...GrantProgram::query()->where('is_active', true)->orderBy('name')->get()
            ->map(fn (GrantProgram $program): array => [$this->programName($program)])->all()]);
        $this->fill($book, 'Aziende', [['Azienda', 'Partita IVA'], ...Client::query()->visibleTo($user)->orderBy('company_name')->get()
            ->map(fn (Client $client): array => [$client->company_name, $client->vat_number])->all()]);
        $book->setActiveSheetIndex(0);

        (new Xlsx($book))->save($path);
    }

    /** @param  array<int, array<int, string|null>>  $lines */
    private function fill(Spreadsheet $book, string $title, array $lines, bool $first = false): void
    {
        $sheet = $first ? $book->getActiveSheet() : $book->createSheet();
        $sheet->setTitle($title);

        foreach ($lines as $row => $line) {
            foreach ($line as $column => $value) {
                // Come testo: una partita IVA perderebbe gli zeri, un nome che comincia per «=» diventerebbe una formula.
                $sheet->setCellValueExplicit([$column + 1, $row + 1], (string) $value, DataType::TYPE_STRING);
            }
        }

        $sheet->getStyle('1:1')->getFont()->setBold(true);

        foreach (array_keys($lines[0]) as $column) {
            $sheet->getColumnDimensionByColumn($column + 1)->setAutoSize(true);
        }
    }

    /**
     * @param  array<int, mixed>  $line
     * @return array<string, int>
     */
    private function headerMap(array $line): array
    {
        $map = [];

        foreach ($line as $column => $label) {
            $label = $this->plain((string) $label);

            foreach (self::COLUMNS as $field => [$name, $others]) {
                if ($label !== '' && ! isset($map[$field]) && in_array($label, array_map($this->plain(...), [$name, ...$others]), true)) {
                    $map[$field] = (int) $column;
                }
            }
        }

        return $map;
    }

    /**
     * @param  array<string, string>  $raw
     * @param  Collection<int, Client>  $clients
     * @param  Collection<int, GrantProgram>  $programs
     * @return array<string, mixed>
     */
    private function row(array $raw, Collection $clients, Collection $programs): array
    {
        $unread = [];
        $row = [
            'client_id' => $this->client($raw['client'] ?? '', $raw['vat'] ?? '', $clients),
            'grant_program_id' => $this->program($raw['program'] ?? '', $programs),
            'status' => $this->status($raw['status'] ?? ''),
            'code' => $raw['code'] ?? '',
            'protocol_number' => $raw['protocol_number'] ?? '',
            'cup' => $raw['cup'] ?? '',
        ];

        foreach (self::DATES as $field) {
            $row[$field] = $this->date($raw[$field] ?? '') ?? '';

            if ($row[$field] === '' && ($raw[$field] ?? '') !== '') {
                $unread[] = self::COLUMNS[$field][0].': «'.$raw[$field].'»';
            }
        }

        foreach (self::MONEY as $field) {
            $value = ItalianNumber::toDecimalString($raw[$field] ?? '');
            $row[$field] = is_numeric($value) ? round((float) $value, 2) : '';

            if ($row[$field] === '' && ($raw[$field] ?? '') !== '') {
                $unread[] = self::COLUMNS[$field][0].': «'.$raw[$field].'»';
            }
        }

        // Quello che c'era scritto e non si è riconosciuto si mostra, non si perde.
        $company = trim(($raw['client'] ?? '').' '.($raw['vat'] ?? ''));

        if ($row['client_id'] === null && $company !== '') {
            $unread[] = 'Azienda: «'.$company.'»';
        }

        if ($row['grant_program_id'] === null && ($raw['program'] ?? '') !== '') {
            $unread[] = 'Bando: «'.$raw['program'].'»';
        }

        if ($row['status'] === null && ($raw['status'] ?? '') !== '') {
            $unread[] = 'Stato: «'.$raw['status'].'»';
        }

        return $row + ['unread' => $unread];
    }

    /** @param  Collection<int, Client>  $clients */
    private function client(string $name, string $vat, Collection $clients): ?int
    {
        $digits = fn (?string $value): string => (string) preg_replace('/\D+/', '', (string) $value);
        $vat = $digits($vat);

        if ($vat !== '') {
            // Excel toglie gli zeri davanti ai numeri.
            $vat = str_pad($vat, 11, '0', STR_PAD_LEFT);

            // Con la partita IVA scritta il nome non basta: se non c'è, è un'altra azienda.
            return $this->only($clients->filter(fn (Client $client): bool => $digits($client->vat_number) === $vat));
        }

        $name = $this->company($name);

        return $name === '' ? null : $this->only($clients->filter(fn (Client $client): bool => $this->company((string) $client->company_name) === $name));
    }

    /** @param  Collection<int, GrantProgram>  $programs */
    private function program(string $name, Collection $programs): ?int
    {
        $name = $this->plain($name);

        return $name === '' ? null : $this->only($programs->filter(fn (GrantProgram $program): bool => in_array($name, array_filter([
            $this->plain((string) $program->name),
            $this->plain((string) $program->code),
            $this->plain($this->programName($program)),
        ]), true)));
    }

    /**
     * Solo se è uno: fra due bandi con lo stesso nome sceglie la persona.
     *
     * @param  Collection<int, covariant Client|GrantProgram>  $found
     */
    private function only(Collection $found): ?int
    {
        return $found->count() === 1 ? (int) $found->first()?->id : null;
    }

    private function programName(GrantProgram $program): string
    {
        return trim($program->name.($program->edition ? ' — '.$program->edition : ''));
    }

    private function status(string $value): ?string
    {
        $value = $this->plain($value);

        foreach (GrantApplicationStatus::registrable() as $status) {
            if ($value !== '' && in_array($value, [$this->plain($status->label()), $this->plain($status->value)], true)) {
                return $status->value;
            }
        }

        return null;
    }

    private function date(string $value): ?string
    {
        if (is_numeric($value)) {
            // Un seriale di Excel fra il 2000 e il 2100: «2025» da solo non è una data.
            return (float) $value >= 36526 && (float) $value < 73416
                ? ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d')
                : null;
        }

        if (preg_match('/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4})$/', $value, $m) === 1) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) === 1) {
            [$day, $month, $year] = [(int) $m[3], (int) $m[2], (int) $m[1]];
        } else {
            return null;
        }

        return $year >= 1900 && checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /** «Rossi S.r.l.», «ROSSI SRL» e «Rossi s r l» sono la stessa azienda. */
    private function company(string $name): string
    {
        return str_replace(' ', '', $this->plain(str_replace('.', '', $name)));
    }

    private function plain(string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9&+]+/', ' ', mb_strtolower(Str::ascii($value))));
    }
}
