<?php

namespace App\Services\Grants\Space;

use App\Models\GrantProgramDocument;
use App\Models\GrantSpaceFile;
use App\Models\GrantTextPage;
use App\Services\Grants\Reading\PdfText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Il testo dei PDF di un bando, conservato pagina per pagina.
 *
 * Aprire un PDF costa memoria: lo si fa una volta, quando arriva. Quelli
 * arrivati prima si estraggono al primo uso.
 */
class DocumentPages
{
    public function __construct(private readonly PdfText $pdf) {}

    /** Solo il testo vero si usa e si cita: una scansione non ne ha. */
    public function isUsable(GrantProgramDocument|GrantSpaceFile $document): bool
    {
        // Senza esito nessuno l'ha ancora aperto: si prova.
        return in_array($document->text_status, [GrantProgramDocument::TEXT_READABLE, null], true);
    }

    /** @return array<int, string> per numero di pagina */
    public function texts(GrantProgramDocument|GrantSpaceFile $document): array
    {
        if (! $this->isUsable($document)) {
            return [];
        }

        $stored = $this->query($document)->orderBy('page')->pluck('text', 'page')->all();

        if ($stored !== []) {
            // I testi conservati prima della pulizia si puliscono qui.
            return array_map($this->pdf->tidy(...), $stored);
        }

        $content = Storage::disk($document->disk)->get($document->path);
        $texts = is_string($content) ? $this->pdf->read($content)['texts'] : [];
        $this->store($document, $texts);

        return $texts;
    }

    public function isStored(GrantProgramDocument|GrantSpaceFile $document): bool
    {
        return $this->query($document)->exists();
    }

    /** Quanto è lungo il testo, senza caricarlo. Null se non è ancora estratto. */
    public function characters(GrantProgramDocument|GrantSpaceFile $document): ?int
    {
        $sum = $this->query($document)->sum(DB::raw('length(text)'));

        return $sum > 0 ? (int) $sum : null;
    }

    /** @param  array<int, string>  $texts */
    public function store(GrantProgramDocument|GrantSpaceFile $document, array $texts): void
    {
        if (! $this->isUsable($document) || $texts === []) {
            return;
        }

        $rows = [];

        foreach ($texts as $page => $text) {
            $rows[] = ['tenant_id' => $document->tenant_id, $this->key($document) => $document->id, 'page' => $page, 'text' => $text];
        }

        // Due lavori insieme sullo stesso PDF: il secondo non aggiunge niente.
        foreach (array_chunk($rows, 50) as $chunk) {
            GrantTextPage::query()->withoutGlobalScopes()->insertOrIgnore($chunk);
        }
    }

    /** @return Builder<GrantTextPage> */
    private function query(GrantProgramDocument|GrantSpaceFile $document): Builder
    {
        return GrantTextPage::query()->withoutGlobalScopes()->where($this->key($document), $document->id);
    }

    private function key(GrantProgramDocument|GrantSpaceFile $document): string
    {
        return $document instanceof GrantSpaceFile ? 'grant_space_file_id' : 'grant_program_document_id';
    }
}
