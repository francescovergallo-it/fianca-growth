<?php

namespace App\Services\Grants\Space;

use App\Models\GrantProgram;
use App\Models\GrantProgramDocument;
use App\Models\GrantSpaceFile;
use Illuminate\Support\Collection;

/** Raccoglie i documenti di un bando per lo Spazio AI. */
class GrantMaterialReader
{
    /** Un PDF non ancora estratto: una pagina fitta. */
    private const TOKENS_PER_PAGE = 1_200;

    public function __construct(private readonly DocumentPages $pages) {}

    /**
     * I documenti che lo spazio può leggere: quelli ufficiali in vigore, poi
     * quelli dello studio.
     *
     * @return Collection<int, GrantProgramDocument|GrantSpaceFile>
     */
    public function documents(GrantProgram $program): Collection
    {
        $rank = array_flip(array_keys(GrantProgramDocument::KINDS));

        return collect($program->officialDocuments()->where('is_current', true)->get()
            ->filter(fn (GrantProgramDocument $document): bool => $document->isPdf())
            ->sortBy(fn (GrantProgramDocument $document): int => $rank[$document->kind] ?? 9)->values()->all())
            ->concat($program->spaceFiles()->get()->all());
    }

    public function hasText(GrantProgram $program): bool
    {
        return $this->documents($program)->contains($this->pages->isUsable(...));
    }

    /** Quanto testo c'è, senza caricarlo. */
    public function tokens(GrantProgram $program): int
    {
        return (int) $this->documents($program)
            ->filter($this->pages->isUsable(...))
            ->sum(function (GrantProgramDocument|GrantSpaceFile $document): int {
                $characters = $this->pages->characters($document);

                return $characters === null ? max(1, (int) $document->pages) * self::TOKENS_PER_PAGE : intdiv($characters, PageSearch::CHARS_PER_TOKEN);
            });
    }

    public function read(GrantProgram $program): GrantMaterial
    {
        $material = new GrantMaterial;

        foreach ($this->documents($program) as $document) {
            if (! $this->pages->isUsable($document)) {
                $material->left[] = $document->label();

                continue;
            }

            $studio = $document instanceof GrantSpaceFile;
            $material->add('D', $studio ? GrantMaterial::STUDIO : GrantMaterial::OFFICIAL, $document->id, $document->label(),
                $studio ? 'dello studio' : (GrantProgramDocument::KINDS[$document->kind] ?? 'Documento'), $this->pages->texts($document));
        }

        return $material;
    }
}
