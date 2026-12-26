<?php

namespace App\Services\Documents\Intake;

use App\Enums\GrantPhase;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentIntake;
use App\Models\DocumentIntakeFile;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Services\Documents\Import\DocumentTypeHints;
use App\Services\Grants\GrantPhaseService;
use App\Services\Grants\Reading\PdfText;
use App\Services\Invoices\FatturaPaParser;
use App\Support\DocxText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Propone azienda, tipo, pratica e requisito di un file, senza AI.
 *
 * Guarda il nome, la cartella e il testo. Ogni proposta porta scritto da dove
 * viene, e resta una proposta: associa solo una persona. Il testo si usa e si
 * dimentica: non finisce nel database né nei log.
 */
class DocumentRecognizer
{
    /** Un documento richiesto è scoperto finché sta in uno di questi stati. */
    public const WAITING = [
        GrantApplicationDocument::STATUS_MISSING,
        GrantApplicationDocument::STATUS_REJECTED,
        GrantApplicationDocument::STATUS_EXPIRED,
    ];

    /** Sotto questi caratteri non è testo, è una scansione. */
    public const MIN_TEXT = 40;

    /** @var array<int, Collection<int, GrantApplicationDocument>> */
    private array $rows = [];

    /** @var array<string, Collection<int, Client>> */
    private array $clients = [];

    /** @var Collection<string, DocumentType>|null */
    private ?Collection $types = null;

    public function __construct(
        private readonly DocumentTypeHints $hints,
        private readonly PdfText $pdf,
        private readonly FatturaPaParser $invoices,
        private readonly GrantPhaseService $phases,
    ) {}

    public function recognize(DocumentIntakeFile $file, DocumentIntake $intake, string $content): void
    {
        $flags = [];
        $reasons = [];
        $extension = mb_strtolower(pathinfo($file->filename, PATHINFO_EXTENSION));
        $holder = in_array($extension, ['xml', 'p7m'], true) ? $this->invoiceHolder($content) : null;
        $text = $holder === null ? $this->text($content, $extension) : null;

        if ($text === null && $holder === null && in_array($extension, ['pdf', 'docx', 'p7m', 'xml'], true)) {
            $flags[] = DocumentIntakeFile::FLAG_UNREADABLE;
            $reasons[] = 'Il file non si apre o è protetto: controllalo a mano.';
        } elseif (in_array($extension, ['pdf', 'jpg', 'jpeg', 'png'], true) && mb_strlen(trim((string) $text)) < self::MIN_TEXT) {
            $reasons[] = 'È una scansione o una foto: dal testo non si ricava niente.';
        }

        if ($holder === null) {
            if (mb_strlen(trim((string) $text)) < self::MIN_TEXT) {
                $flags[] = DocumentIntakeFile::FLAG_NO_TEXT;
            }

            if ($this->looksReserved($file, (string) $text)) {
                $flags[] = DocumentIntakeFile::FLAG_MAYBE_RESERVED;
            }
        }

        $this->proposeType($file, $holder !== null, (string) $text, $flags, $reasons);
        $this->proposeClient($file, $intake, $holder ?? [], (string) $text, $flags, $reasons);
        $this->proposeDates($file, (string) $text, $reasons);
        $this->spotDuplicate($file, $intake, $flags, $reasons);

        $file->fill(['flags' => array_values(array_unique($flags)), 'reasons' => $reasons]);
        $this->proposePractice($file, $intake);
        $file->status = $file->settledStatus();
    }

    /**
     * Il documento richiesto da una pratica a cui il file può rispondere.
     *
     * Solo se la risposta è una: fra due pratiche che chiedono la stessa cosa
     * sceglie la persona.
     */
    public function proposePractice(DocumentIntakeFile $file, DocumentIntake $intake): void
    {
        $file->grant_application_document_id = null;
        $older = $this->isOlder($file);
        $file->flags = [
            ...array_values(array_diff($file->flags ?? [], [DocumentIntakeFile::FLAG_OLDER])),
            ...($older ? [DocumentIntakeFile::FLAG_OLDER] : []),
        ];

        if ($file->client_id === null || $file->document_type_id === null || $older) {
            return;
        }

        $taken = DocumentIntakeFile::query()->open()
            ->whereKeyNot($file->id)
            ->whereNotNull('grant_application_document_id')
            ->pluck('grant_application_document_id');
        $rows = $this->openRows($file->client_id)
            ->where('document_type_id', $file->document_type_id)
            ->whereNotIn('id', $taken);

        if ($intake->application?->client_id === $file->client_id) {
            $rows = $rows->where('grant_application_id', $intake->grant_application_id);
        }

        if ($rows->pluck('grant_application_id')->unique()->count() === 1) {
            $file->grant_application_document_id = $rows->firstOrFail()->id;
        }
    }

    /**
     * I documenti che le pratiche di un'azienda aspettano ancora.
     *
     * @return Collection<int, GrantApplicationDocument>
     */
    public function openRows(int $clientId): Collection
    {
        return $this->rows[$clientId] ??= GrantApplicationDocument::query()
            ->required()
            ->whereNotNull('document_type_id')
            ->whereIn('status', self::WAITING)
            ->whereHas('application', fn ($query) => $query->where('client_id', $clientId))
            ->with(['application', 'documentType'])
            ->orderBy('grant_application_id')->orderBy('phase_number')->orderBy('sort_order')->orderBy('id')
            ->get()
            ->filter(fn (GrantApplicationDocument $row): bool => $row->application instanceof GrantApplication
                // Di una pratica già avviata si portano dentro anche i documenti della domanda.
                && (($row->application->isBeingImported() && $row->phase->current() === GrantPhase::Application)
                    || $this->phases->frozenReason($row->application, $row->phase, $row->phase_number) === null))
            ->values()
            ->toBase();
    }

    /** In archivio c'è già una versione più recente: questa ci entra come versione passata. */
    public function isOlder(DocumentIntakeFile $file): bool
    {
        $type = $this->typeOf($file);

        return $type?->is_versioned === true && $file->client_id !== null && $file->document_date !== null
            && ClientDocument::query()
                ->where('client_id', $file->client_id)->where('document_type_id', $type->id)->current()
                ->when($type->requires_year, fn ($query) => $query->where('reference_year', $file->reference_year))
                ->whereDate('document_date', '>', $file->document_date)
                ->exists();
    }

    /** Potrebbe essere un documento riservato, qualunque tipo gli sia stato dato. */
    public function looksReserved(DocumentIntakeFile $file, string $text): bool
    {
        // Anche il nome della cartella del Drive da cui si è partiti.
        $root = $file->intake?->source === DocumentIntake::SOURCE_DRIVE ? $file->intake->label.'/' : '';

        return $this->hints->looksReserved($file->filename, $root.$file->folder_path, $text);
    }

    /** Il testo del file, se ce l'ha. Null se non si riesce ad aprirlo. */
    public function text(string $content, string $extension): ?string
    {
        try {
            return match ($extension) {
                'pdf' => $this->pdf->plain($content),
                'docx' => DocxText::from($content),
                'xml', 'p7m' => null,
                default => '',
            };
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  list<string>  $flags
     * @param  list<string>  $reasons
     */
    private function proposeType(DocumentIntakeFile $file, bool $isInvoice, string $text, array &$flags, array &$reasons): void
    {
        if ($isInvoice) {
            $file->document_type_id = $this->types()->get('fattura')?->id;
            $reasons[] = 'Tipo: è una fattura elettronica.';

            return;
        }

        $byName = $this->types()->only($this->hints->fromName($file->filename));
        $byText = $this->types()->only($this->hints->fromText($text));
        // «only» segue l'ordine del catalogo: qui serve quello degli indizi.
        $first = fn (array $codes): ?string => collect($codes)->first(fn (string $code): bool => $this->types()->has($code));
        $agreed = $first(array_intersect($this->hints->fromText($text), $byName->keys()->all()));
        $code = $agreed ?? $first($this->hints->fromText($text)) ?? $first($this->hints->fromName($file->filename));

        if ($code === null) {
            $reasons[] = 'Tipo: non riconosciuto.';

            return;
        }

        $file->document_type_id = $this->types()->get($code)?->id;

        if ($agreed === null && $byName->isNotEmpty() && $byText->isNotEmpty()) {
            $flags[] = DocumentIntakeFile::FLAG_TYPE_CONFLICT;
            $reasons[] = 'Tipo: il nome del file e il contenuto dicono due cose diverse.';

            return;
        }

        $reasons[] = 'Tipo: '.match (true) {
            $agreed !== null => 'dal nome e dal contenuto.',
            $byText->isNotEmpty() => 'dal contenuto.',
            default => 'solo dal nome del file.',
        };
    }

    /**
     * @param  list<string>  $holder  partita IVA e codice fiscale di chi ha ricevuto la fattura
     * @param  list<string>  $flags
     * @param  list<string>  $reasons
     */
    private function proposeClient(DocumentIntakeFile $file, DocumentIntake $intake, array $holder, string $text, array &$flags, array &$reasons): void
    {
        $clients = $this->clients($file->tenant_id);
        $hint = $intake->grant_application_id !== null ? $intake->application?->client : $intake->client;
        $codes = $holder !== [] ? $holder : $this->fiscalCodes($text);

        $byCode = $clients->filter(fn (Client $c): bool => array_intersect($this->codesOf($c), $codes) !== []);
        $byName = $clients->filter(fn (Client $c): bool => $this->names($c, $file->folder_path.' '.$file->filename));
        $strong = $byCode->isNotEmpty() ? $byCode : $byName;
        $how = $byCode->isNotEmpty() ? 'dalla partita IVA' : 'dal nome della cartella o del file';

        if ($strong->isEmpty() && $text !== '') {
            $strong = $clients->filter(fn (Client $c): bool => $this->names($c, mb_substr($text, 0, 4000)));
            $how = 'dal nome scritto nel documento';
        }

        if ($hint !== null) {
            if ($strong->isNotEmpty() && ! $strong->contains('id', $hint->id)) {
                $flags[] = DocumentIntakeFile::FLAG_OTHER_COMPANY;
                $this->assign($file, $strong, $intake, 'Azienda: sembra di un\'altra, non di '.$hint->company_name.'.', $flags, $reasons);

                return;
            }

            $file->client_id = $hint->id;
            $type = $this->typeOf($file);

            // Una visura porta sempre la partita IVA dell'azienda: se ce n'è un'altra, il dubbio va detto.
            if ($type?->is_base_document === true && $codes !== [] && $this->codesOf($hint) !== [] && $byCode->isEmpty()) {
                $flags[] = DocumentIntakeFile::FLAG_OTHER_COMPANY;
                $reasons[] = 'Azienda: nel documento non c\'è la partita IVA di '.$hint->company_name.', ce n\'è un\'altra.';

                return;
            }

            $reasons[] = 'Azienda: quella scelta per il lotto.';

            return;
        }

        if ($strong->isEmpty()) {
            $reasons[] = 'Azienda: non riconosciuta.';

            return;
        }

        $this->assign($file, $strong, $intake, "Azienda: {$how}.", $flags, $reasons);
    }

    /**
     * @param  Collection<int, Client>  $found
     * @param  list<string>  $flags
     * @param  list<string>  $reasons
     */
    private function assign(DocumentIntakeFile $file, Collection $found, DocumentIntake $intake, string $reason, array &$flags, array &$reasons): void
    {
        $visible = $intake->creator?->visibleClientIds();
        $mine = $visible === null ? $found : $found->whereIn('id', $visible);

        if ($mine->isEmpty()) {
            $flags[] = DocumentIntakeFile::FLAG_NOT_ASSIGNED;
            $reasons[] = 'Azienda: sembra di un\'azienda che non segui. Lo può sistemare un amministratore.';

            return;
        }

        if ($found->count() > 1) {
            $reasons[] = 'Azienda: più di una possibile, scegli quella giusta.';

            return;
        }

        $file->client_id = $found->firstOrFail()->id;
        $reasons[] = $reason;
    }

    /** @param  list<string>  $reasons */
    private function proposeDates(DocumentIntakeFile $file, string $text, array &$reasons): void
    {
        $type = $this->typeOf($file);
        $text = (string) preg_replace('/\s+/u', ' ', mb_strtolower($text));

        if ($type?->requires_year === true && $file->reference_year === null) {
            preg_match_all('~31[/.\- ](?:12|dicembre)[/.\- ](20\d{2})~u', $text, $closing);
            preg_match_all('/(?<!\d)(20\d{2})(?!\d)/', $file->filename, $named);
            $years = array_values(array_unique($named[1])) ?: array_slice($closing[1], 0, 1);

            if (count($years) === 1) {
                $file->reference_year = (int) $years[0];
            }
        }

        if ($type?->dateNeeded() !== 'document_date' || $file->document_date !== null) {
            return;
        }

        $day = '(\d{1,2})[/.\-](\d{1,2})[/.\-](20\d{2})';

        if (preg_match("~(?:estratto dal registro (?:delle )?imprese in data|data (?:di )?(?:estrazione|richiesta|rilascio|emissione)|rilasciat[oa] il|evasione del)\D{0,20}{$day}~u", $text, $m) === 1
            && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            $date = Carbon::create((int) $m[3], (int) $m[2], (int) $m[1]);

            if ($date !== null && ! $date->isFuture()) {
                $file->document_date = $date;
                $reasons[] = 'Data: scritta nel documento.';
            }
        }
    }

    /**
     * @param  list<string>  $flags
     * @param  list<string>  $reasons
     */
    private function spotDuplicate(DocumentIntakeFile $file, DocumentIntake $intake, array &$flags, array &$reasons): void
    {
        $document = ClientDocument::query()->where('file_hash', $file->file_hash)->with('client')->latest('id')->first();

        if ($document !== null) {
            $visible = $intake->creator?->visibleClientIds();
            $seen = $visible === null || in_array($document->client_id, $visible, false);
            $flags[] = DocumentIntakeFile::FLAG_DUPLICATE;
            $reasons[] = $seen
                ? "Doppione: è già in archivio, «{$document->title}» di ".($document->client->company_name ?? 'un\'azienda').'.'
                : 'Doppione: è già in archivio, in un\'azienda che non segui.';

            return;
        }

        $twin = DocumentIntakeFile::query()->open()->where('file_hash', $file->file_hash)->whereKeyNot($file->id)->first();

        if ($twin !== null) {
            $flags[] = DocumentIntakeFile::FLAG_DUPLICATE;
            $reasons[] = $twin->document_intake_id === $file->document_intake_id
                ? "Doppione: è uguale a «{$twin->filename}»."
                : 'Doppione: lo stesso file aspetta già in un altro lotto.';
        }
    }

    /**
     * Partita IVA e codice fiscale del cliente in una fattura elettronica.
     *
     * @return list<string>|null null se non è una fattura
     */
    private function invoiceHolder(string $content): ?array
    {
        $xml = $this->invoices->extractXml($content);

        if ($xml === null || ! str_contains($xml->getName(), 'FatturaElettronica')) {
            return null;
        }

        $found = [];

        foreach (['IdCodice', 'CodiceFiscale'] as $tag) {
            foreach ($xml->xpath("//*[local-name()='CessionarioCommittente']//*[local-name()='{$tag}']") ?: [] as $node) {
                $found[] = mb_strtoupper(trim((string) $node));
            }
        }

        return array_values(array_unique($found));
    }

    /** @return list<string> */
    private function fiscalCodes(string $text): array
    {
        preg_match_all('/(?<!\d)\d{11}(?!\d)|(?<![A-Z0-9])[A-Z]{6}\d{2}[A-Z]\d{2}[A-Z]\d{3}[A-Z](?![A-Z0-9])/', mb_strtoupper($text), $found);

        return array_values(array_unique($found[0]));
    }

    /** @return list<string> */
    public function codesOf(Client $client): array
    {
        return array_values(array_filter(array_map(
            fn (?string $code): string => (string) preg_replace('/^IT(?=\d{11}$)|[^A-Z0-9]/', '', mb_strtoupper((string) $code)),
            [$client->vat_number, $client->fiscal_code]
        )));
    }

    private function names(Client $client, string $where): bool
    {
        $name = $this->plain($client->company_name);
        $short = trim((string) preg_replace('/ (s ?r ?l ?s?|s ?p ?a|s ?n ?c|s ?a ?s|soc(ieta)? coop(erativa)?|unipersonale)(?= |$)/', ' ', " {$name} "));

        return mb_strlen($short) >= 4 && str_contains($this->plain($where).' ', ' '.$short.' ');
    }

    private function plain(string $value): string
    {
        $value = strtr(mb_strtolower($value), ['à' => 'a', 'è' => 'e', 'é' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u']);

        return ' '.trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value));
    }

    /** @return Collection<int, Client> */
    private function clients(string $tenantId): Collection
    {
        return $this->clients[$tenantId] ??= Client::query()->where('tenant_id', $tenantId)
            ->get(['id', 'tenant_id', 'company_name', 'vat_number', 'fiscal_code'])->toBase();
    }

    private function typeOf(DocumentIntakeFile $file): ?DocumentType
    {
        return $file->document_type_id === null ? null : $this->types()->firstWhere('id', $file->document_type_id);
    }

    /** @return Collection<string, DocumentType> */
    public function types(): Collection
    {
        return $this->types ??= DocumentType::query()->active()->get()->keyBy('code')->toBase();
    }
}
