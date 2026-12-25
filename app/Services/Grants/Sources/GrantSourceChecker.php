<?php

namespace App\Services\Grants\Sources;

use App\Enums\GrantProgramStatus;
use App\Models\GrantProgramChange;
use App\Models\GrantProgramSource;
use App\Services\Grants\Reading\DownloadRefused;
use App\Services\Grants\Reading\PdfText;
use App\Services\Grants\Reading\PublicFileClient;
use App\Services\Radar\BandoPdfCollector;
use App\Services\Radar\ItalianDates;
use App\Services\Radar\RadarScoring;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Rilegge una fonte e scrive che cosa dice. Sul bando non cambia niente.
 *
 * Se la pagina non risponde o non si fa leggere resta l'ultima lettura buona:
 * un errore non vuol dire «chiuso».
 */
class GrantSourceChecker
{
    private const MIN_TEXT = 200;

    private const MAX_TEXT = 200_000;

    private const MAX_CHANGES = 20;

    /** Righe che parlano di regole, dotazione o requisiti. */
    private const RELEVANT = '/(*UCP)(dotazion|risorse|plafond|contribut|agevolazion|intensit|percentual|%|€|\beuro\b|beneficiar|destinatar|requisit|ammissibil|\bspes[ae]\b|massimal|\bminim|ateco|\bregime\b)/iu';

    /** Le notizie accanto al bando: una gara o un concorso hanno la loro scadenza. */
    private const OTHER_CALLS = '/(*UCP)\b(offert[ae]|gar[ae]|appalt\w+|fornitor\w+|concors\w+|assunzion\w+)\b/iu';

    /** @var array<string, array{lines: array<int, string>, documents: array<int, string>, etag: string|null, last_modified: string|null}> */
    private array $pages = [];

    public function __construct(
        private readonly PublicFileClient $client,
        private readonly RobotsRules $robots,
        private readonly BandoPdfCollector $attachments,
        private readonly PdfText $pdf,
    ) {}

    /**
     * @return bool falso se la fonte non si è fatta leggere
     */
    public function check(GrantProgramSource $source): bool
    {
        if ($source->is_manual) {
            return false;
        }

        try {
            $page = $this->page($source);
        } catch (DownloadRefused $exception) {
            $source->forceFill([
                'last_checked_at' => Carbon::now(),
                'last_error' => mb_substr($exception->getMessage(), 0, 500),
                'failures' => $source->failures + 1,
            ])->save();

            return false;
        }

        $before = $this->values($source);
        $first = $source->last_success_at === null;

        $source->forceFill([
            'last_checked_at' => Carbon::now(),
            'last_success_at' => Carbon::now(),
            'last_error' => null,
            'failures' => 0,
        ]);

        if ($page === null) {
            // Pagina identica: una scadenza ormai passata però non è più una scadenza letta.
            if ($source->read_deadline?->lt(Carbon::now('Europe/Rome')->startOfDay()->shiftTimezone('UTC'))) {
                $source->read_deadline = null;
            }
        } else {
            $this->interpret($source, $page, $first);
        }

        $source->save();
        $this->remember($source, $before);

        return true;
    }

    /** @return array<string, string|null> */
    public function values(GrantProgramSource $source): array
    {
        return [
            'read_status' => $source->read_status?->label(),
            'read_deadline' => $source->read_deadline?->format('d/m/Y')
                ?? ($source->read_exhaustion ? 'Fino a esaurimento delle risorse' : null),
        ];
    }

    /**
     * Ogni cambio letto su una fonte resta nello storico del bando.
     *
     * @param  array<string, string|null>  $before
     */
    public function remember(GrantProgramSource $source, array $before, ?int $userId = null): void
    {
        foreach ($this->values($source) as $field => $value) {
            if ($value !== $before[$field]) {
                GrantProgramChange::query()->create([
                    'tenant_id' => $source->tenant_id,
                    'grant_program_id' => $source->grant_program_id,
                    'field' => $field,
                    'old_value' => $before[$field],
                    'new_value' => $value,
                    'source' => $source->name.': '.mb_substr($source->url, 0, 1700),
                    'user_id' => $userId,
                ]);
            }
        }
    }

    /**
     * @param  array{lines: array<int, string>, documents: array<int, string>, etag: string|null, last_modified: string|null}  $page
     */
    private function interpret(GrantProgramSource $source, array $page, bool $first): void
    {
        $text = implode("\n", $page['lines']);
        $notice = RadarScoring::noticeStatus('', '', $text);
        $own = array_values(array_filter($page['lines'], fn (string $line): bool => preg_match(self::OTHER_CALLS, $line) !== 1));
        $deadline = ItalianDates::extractDeadline(implode("\n", $own), Carbon::now('Europe/Rome')->toImmutable());

        if (! $first && $notice !== $source->read_notice && in_array($notice, ['aperto', 'prorogato'], true)) {
            $source->reopened_hint = true;
        } elseif (in_array($notice, ['sospeso', 'chiuso'], true)) {
            $source->reopened_hint = false;
        }

        $source->read_notice = $notice;
        $source->read_status = match ($notice) {
            'sospeso' => GrantProgramStatus::Suspended,
            'chiuso' => GrantProgramStatus::Closed,
            'aperto', 'prorogato' => GrantProgramStatus::Open,
            default => null,
        };
        $source->forceFill(['read_deadline' => $deadline]);
        $source->read_exhaustion = RadarScoring::declaresExhaustion('', '', $text);
        $source->read_by = null;
        $source->read_excerpt = $this->excerpt($page['lines'], $own, $notice, $deadline);
        $source->etag = $page['etag'];
        $source->last_modified = $page['last_modified'];

        // I documenti si confrontano come righe: un PDF nuovo è una novità da guardare.
        $lines = [...$page['lines'], ...array_map(fn (string $name): string => 'Documento pubblicato: '.$name, $page['documents'])];
        $source->page_text = implode("\n", $lines);
        $source->baseline_text ??= $source->page_text;
        $source->text_changes = $this->newLines($source->baseline_text, $lines) ?: null;
    }

    /**
     * @param  array<int, string>  $lines
     * @return array<int, string>
     */
    private function newLines(string $baseline, array $lines): array
    {
        $known = array_flip(array_map($this->normalized(...), explode("\n", $baseline)));

        $new = array_filter($lines, fn (string $line): bool => ! isset($known[$this->normalized($line)])
            && (str_starts_with($line, 'Documento pubblicato: ')
                || (mb_strlen($line) >= 15 && preg_match(self::RELEVANT, $line) === 1)));

        return array_map(fn (string $line): string => mb_strimwidth($line, 0, 400, '…'), array_slice(array_values(array_unique($new)), 0, self::MAX_CHANGES));
    }

    private function normalized(string $line): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}%€]+/u', ' ', mb_strtolower($line));
    }

    /**
     * @param  array<int, string>  $lines
     * @param  array<int, string>  $own  senza le righe di gare e concorsi
     */
    private function excerpt(array $lines, array $own, ?string $notice, ?string $deadline): ?string
    {
        $found = [];

        foreach ($lines as $line) {
            if ($notice !== null && ! isset($found['status']) && RadarScoring::noticeStatus('', '', $line) === $notice) {
                $found['status'] = mb_strimwidth($line, 0, 300, '…');
            }

        }

        foreach ($own as $line) {
            if ($deadline !== null && ! isset($found['deadline']) && ItalianDates::extractDeadline($line) === $deadline) {
                $found['deadline'] = mb_strimwidth($line, 0, 300, '…');
            }
        }

        return $found === [] ? null : implode("\n", array_unique($found));
    }

    /**
     * @return array{lines: array<int, string>, documents: array<int, string>, etag: string|null, last_modified: string|null}|null null se la pagina non è cambiata
     *
     * @throws DownloadRefused
     */
    private function page(GrantProgramSource $source): ?array
    {
        // La stessa pagina può servire più bandi: si scarica una volta per giro.
        if (isset($this->pages[$source->url])) {
            return $this->pages[$source->url];
        }

        if (! $this->robots->allows($source->url)) {
            throw new DownloadRefused('Il sito chiede ai programmi automatici di non leggere questa pagina: va guardata a mano.');
        }

        ['response' => $response, 'url' => $url] = $this->client->get($source->url, array_filter([
            'If-None-Match' => $source->etag,
            'If-Modified-Since' => $source->last_modified,
        ]));

        if ($response->status() === 304) {
            return null;
        }

        $body = $response->body();
        $isPdf = str_starts_with(ltrim(substr($body, 0, 1024)), '%PDF');
        $lines = $isPdf ? $this->split((string) $this->pdf->plain($body)) : $this->htmlLines($body);

        if (mb_strlen(implode(' ', $lines)) < self::MIN_TEXT) {
            throw new DownloadRefused($isPdf
                ? 'Il PDF è una scansione: il testo non si legge, va guardato a mano.'
                : 'La pagina si vede solo nel browser o dopo l\'accesso: va guardata a mano.');
        }

        $documents = $isPdf ? [] : array_map(
            fn (array $link): string => $link['label'],
            $this->attachments->findAttachmentLinks($body, $url)
        );

        return $this->pages[$source->url] = [
            'lines' => $lines,
            'documents' => array_values(array_unique($documents)),
            'etag' => $this->header($response->header('ETag'), 500),
            'last_modified' => $this->header($response->header('Last-Modified'), 100),
        ];
    }

    private function header(string $value, int $max): ?string
    {
        return $value === '' || strlen($value) > $max ? null : $value;
    }

    /** @return array<int, string> */
    private function htmlLines(string $html): array
    {
        if (! mb_check_encoding($html, 'UTF-8')) {
            $html = (string) mb_convert_encoding($html, 'UTF-8', 'Windows-1252');
        }

        try {
            $html = (string) preg_replace('~<(script|style|noscript|nav|header|footer|template|svg)\b.*?</\1\s*>|<!--.*?-->~is', ' ', $html);
            $html = (string) preg_replace('~</?(p|div|li|ul|ol|tr|td|th|table|h[1-6]|br|section|article|main|aside|dt|dd|dl|option|button|form)\b[^>]*>~i', "\n", $html);
        } catch (Throwable) {
            return [];
        }

        return $this->split(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** @return array<int, string> */
    private function split(string $text): array
    {
        $lines = array_map(
            fn (string $line): string => trim((string) preg_replace('/\s+/u', ' ', $line)),
            preg_split('/\R/u', mb_substr(mb_scrub($text), 0, self::MAX_TEXT)) ?: []
        );

        return array_values(array_filter($lines, fn (string $line): bool => $line !== ''));
    }
}
