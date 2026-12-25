<?php

namespace App\Services\Grants\Reading;

use App\Models\GrantProgram;
use App\Models\GrantProgramDocument;
use App\Models\User;
use App\Services\Documents\Contracts\FileScanner;
use App\Services\Drive\DriveCopyService;
use App\Services\Grants\Space\DocumentPages;
use App\Services\Radar\BandoPdfCollector;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * L'archivio dei documenti ufficiali di un bando: li scarica dalla pagina
 * dell'ente o li riceve da una persona, e tiene le versioni.
 */
class GrantDocumentStore
{
    private const DISK = 'local';

    /** File presi da una pagina, al massimo: una pagina-indice ne elenca centinaia. */
    private const MAX_LINKS = 20;

    private const MIME = [
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'rtf' => 'application/rtf',
        'zip' => 'application/zip',
        'p7m' => 'application/pkcs7-mime',
    ];

    public function __construct(
        private readonly PublicFileClient $client,
        private readonly BandoPdfCollector $links,
        private readonly FileScanner $scanner,
        private readonly DriveCopyService $drive,
        private readonly PdfText $text,
        private readonly DocumentPages $pages,
    ) {}

    /**
     * Cerca nella pagina ufficiale e archivia quello che trova.
     *
     * @return array<int, array{title: string, url: string, reason: string}> quello che non si è potuto scaricare
     */
    public function collect(GrantProgram $program): array
    {
        $url = trim((string) $program->official_url);

        if ($url === '') {
            return [];
        }

        try {
            ['response' => $page, 'url' => $pageUrl] = $this->client->get($url, $this->validators($program, $url));
        } catch (DownloadRefused $exception) {
            return [['title' => 'Pagina ufficiale', 'url' => $url, 'reason' => $exception->getMessage()]];
        }

        // Il link ufficiale porta dritto al PDF.
        if ($page->status() === 304 || $this->isPdf($page->body())) {
            return array_filter([$this->keep($program, $page, [
                'url' => $url, 'label' => $this->nameFrom($pageUrl, 'Avviso'), 'ext' => 'pdf', 'kind' => GrantProgramDocument::AVVISO, 'certain' => true,
            ])]);
        }

        $links = $this->links->findAttachmentLinks($page->body(), $pageUrl);
        $order = array_flip(array_keys(GrantProgramDocument::KINDS));
        usort($links, fn (array $a, array $b): int => $order[$a['kind']] <=> $order[$b['kind']]);

        $problems = [];

        foreach (array_slice($links, self::MAX_LINKS) as $left) {
            $problems[] = ['title' => $left['label'], 'url' => $left['url'], 'reason' => 'La pagina ha troppi file: questo non l\'ho scaricato. Se serve, caricalo tu.'];
        }

        foreach (array_slice($links, 0, self::MAX_LINKS) as $link) {
            try {
                ['response' => $file] = $this->client->get($link['url'], $this->validators($program, $link['url']));
                $problem = $this->keep($program, $file, $link);
            } catch (DownloadRefused $exception) {
                $problem = $link['certain'] ? ['title' => $link['label'], 'url' => $link['url'], 'reason' => $exception->getMessage()] : null;
            }

            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /**
     * Un file caricato a mano, quando il sito non lo lascia scaricare.
     *
     * @throws RuntimeException con un motivo leggibile
     */
    public function upload(GrantProgram $program, UploadedFile $file, string $kind, User $actor): GrantProgramDocument
    {
        $content = (string) $file->get();
        $name = mb_substr($file->getClientOriginalName(), 0, 255);

        if (! $this->isPdf($content)) {
            throw new RuntimeException("«{$name}» non è un PDF leggibile.");
        }

        $document = $this->save($program, $content, [
            'kind' => $kind,
            'title' => mb_substr(pathinfo($name, PATHINFO_FILENAME) ?: 'Documento', 0, 300),
            'uploaded_by' => $actor->id,
            'original_filename' => $name,
            'mime_type' => self::MIME['pdf'],
        ], 'pdf');

        // Già in archivio con un altro tipo: vale quello scelto dalla persona.
        $document->update(['kind' => $kind]);

        return $document;
    }

    /**
     * @param  array{url: string, label: string, ext: string, kind: string, certain: bool}  $link
     * @return array{title: string, url: string, reason: string}|null
     */
    private function keep(GrantProgram $program, Response $file, array $link): ?array
    {
        // Il sito dice che non è cambiato: è già in archivio.
        if ($file->status() === 304) {
            return null;
        }

        $content = $file->body();
        $problem = fn (string $reason): array => ['title' => $link['label'], 'url' => $link['url'], 'reason' => $reason];

        if ($content === '') {
            return $link['certain'] ? $problem('Il file è vuoto.') : null;
        }

        $pdf = $this->isPdf($content);

        if (! $pdf && ($link['ext'] === 'pdf' || ! $link['certain'] || $this->isWebPage($content))) {
            return $link['certain'] ? $problem('Al posto del file il sito mostra una pagina: forse serve un accesso.') : null;
        }

        $extension = $pdf ? 'pdf' : $link['ext'];

        try {
            $this->save($program, $content, [
                'kind' => $link['kind'],
                'title' => $link['label'],
                'source_url' => $link['url'],
                'etag' => $this->header($file, 'ETag', 255),
                'last_modified' => $this->header($file, 'Last-Modified', 100),
                'original_filename' => mb_substr($this->nameFrom($link['url'], $link['label']), 0, 240).'.'.$extension,
                'mime_type' => self::MIME[$extension] ?? 'application/octet-stream',
            ], $extension);
        } catch (RuntimeException $exception) {
            return $problem($exception->getMessage());
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function save(GrantProgram $program, string $content, array $attributes, string $extension): GrantProgramDocument
    {
        $hash = hash('sha256', $content);
        $documents = GrantProgramDocument::query()->withoutGlobalScopes()->where('grant_program_id', $program->id);
        $same = (clone $documents)->where('sha256', $hash)->first();
        $url = $attributes['source_url'] ?? null;
        $previous = $url === null ? null
            : (clone $documents)->where('source_url', $url)->where('sha256', '!=', $hash)->orderByDesc('version')->first();

        // Lo stesso file, anche da un altro indirizzo: una copia sola.
        if ($same !== null) {
            if (! $same->is_current) {
                (clone $documents)->where('source_url', $same->source_url)->update(['is_current' => false]);
                $same->update(['is_current' => true]);
            }

            return $same;
        }

        $path = sprintf('grant-documents/%s/%d/%s.%s', $program->tenant_id, $program->id, Str::uuid(), $extension);
        $disk = Storage::disk(self::DISK);

        if (! $disk->put($path, $content)) {
            throw new RuntimeException('Il file non è stato salvato. Riprova.');
        }

        $verdict = $this->scanner->scan($disk->path($path));

        if ($verdict->isInfected()) {
            $disk->delete($path);

            throw new RuntimeException('Segnalato dall\'antivirus: non l\'ho tenuto.');
        }

        $text = $extension === 'pdf' ? $this->text->read($content) : null;

        $document = GrantProgramDocument::query()->create($attributes + [
            'tenant_id' => $program->tenant_id,
            'grant_program_id' => $program->id,
            'sha256' => $hash,
            'version' => $previous === null ? 1 : $previous->version + 1,
            'is_current' => true,
            'acquired_at' => Carbon::now(),
            'disk' => self::DISK,
            'path' => $path,
            'size' => strlen($content),
            'text_status' => $text['status'] ?? null,
            'pages' => $text['count'] ?? null,
            'scan_status' => $verdict->status,
        ]);

        $this->pages->store($document, $text['texts'] ?? []);

        if ($previous !== null) {
            (clone $documents)->where('source_url', $url)->where('id', '!=', $document->id)->update(['is_current' => false]);
        }

        $this->drive->request($document);

        return $document;
    }

    /**
     * «Mandamelo solo se è cambiato», per un file già in archivio.
     *
     * @return array<string, string>
     */
    private function validators(GrantProgram $program, string $url): array
    {
        $known = GrantProgramDocument::query()->withoutGlobalScopes()
            ->where('grant_program_id', $program->id)->where('source_url', $url)->where('is_current', true)->first();

        return array_filter([
            'If-None-Match' => (string) $known?->etag,
            'If-Modified-Since' => (string) $known?->last_modified,
        ]);
    }

    private function header(Response $response, string $name, int $max): ?string
    {
        $value = trim((string) $response->header($name));

        return $value === '' || mb_strlen($value) > $max ? null : $value;
    }

    private function isPdf(string $content): bool
    {
        return str_contains(substr($content, 0, 1024), '%PDF-');
    }

    private function isWebPage(string $content): bool
    {
        return preg_match('/<(!doctype\s+html|html|head|body)\b/i', substr($content, 0, 2048)) === 1;
    }

    private function nameFrom(string $url, string $fallback): string
    {
        $name = trim(rawurldecode(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_FILENAME)));

        return mb_check_encoding($name, 'UTF-8') && $name !== '' ? mb_substr($name, 0, 240) : mb_substr($fallback, 0, 240);
    }
}
