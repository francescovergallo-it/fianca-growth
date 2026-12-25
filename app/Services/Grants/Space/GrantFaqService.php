<?php

namespace App\Services\Grants\Space;

use App\Enums\AuditAction;
use App\Models\GrantFaq;
use App\Models\GrantProgram;
use App\Models\GrantProgramDocument;
use App\Models\GrantSpaceFile;
use App\Models\GrantSpaceQuestion;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Grants\Reading\PdfText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Le domande frequenti di un bando, e le risposte già date che assomigliano a
 * una domanda nuova. Senza AI e senza costo.
 *
 * @phpstan-import-type Citation from GrantMaterial
 */
class GrantFaqService
{
    private const SIMILAR = 0.5;

    private const MAX_SIMILAR = 3;

    public function __construct(
        private readonly GrantMaterialReader $materials,
        private readonly PageSearch $search,
        private readonly PdfText $pdf,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<int, array<string, mixed>> prima quelle sicure, in ordine di domanda */
    public function rows(GrantProgram $program): array
    {
        $current = $this->current($program);

        return GrantFaq::query()->where('grant_program_id', $program->id)->orderBy('id')->get()
            ->map(fn (GrantFaq $faq): array => $this->row($faq, $current))
            ->sortBy('stale')->values()->all();
    }

    /** La risposta ha tutte le fonti ritrovate: si può proporre per le FAQ. */
    public function isProposable(GrantSpaceQuestion $question): bool
    {
        $citations = $question->citations ?? [];

        return $question->status === GrantSpaceQuestion::READY && $question->found === true
            && $citations !== [] && ! in_array(false, array_column($citations, 'verified'), true);
    }

    /**
     * @throws RuntimeException con un motivo leggibile
     */
    public function add(GrantSpaceQuestion $source, string $question, string $answer, User $actor): GrantFaq
    {
        $program = $source->program;

        if ($program === null || ! $this->isProposable($source)) {
            throw new RuntimeException('Questa risposta non ha tutte le fonti ritrovate nei documenti: non può andare nelle FAQ.');
        }

        return DB::transaction(function () use ($source, $program, $question, $answer, $actor): GrantFaq {
            GrantSpaceQuestion::query()->whereKey($source->id)->lockForUpdate()->first();

            if (GrantFaq::query()->where('grant_space_question_id', $source->id)->exists()) {
                throw new RuntimeException('Questa risposta è già nelle FAQ del bando.');
            }

            return $this->check(new GrantFaq([
                'tenant_id' => $program->tenant_id,
                'grant_program_id' => $program->id,
                'grant_space_question_id' => $source->id,
                'citations' => $source->citations ?? [],
                'answer' => (string) $source->answer,
            ]), $program, $question, $answer, $actor);
        });
    }

    /**
     * Correggere vuol dire ricontrollare: vale da adesso, a nome di chi salva.
     *
     * @throws RuntimeException con un motivo leggibile
     */
    public function update(GrantFaq $faq, GrantProgram $program, string $question, string $answer, User $actor): GrantFaq
    {
        return DB::transaction(fn (): GrantFaq => $this->check(GrantFaq::query()->lockForUpdate()->findOrFail($faq->id), $program, $question, $answer, $actor));
    }

    public function remove(GrantFaq $faq, User $actor): void
    {
        DB::transaction(function () use ($faq, $actor): void {
            $this->audit->log(AuditAction::GrantFaqRemoved, $faq, ['question' => $faq->question], $actor);
            $faq->delete();
        });
    }

    /**
     * Domande simili già risposte in questo bando. Si propongono, non si
     * riusano da sole: due domande quasi uguali possono avere risposte diverse.
     *
     * @return array<int, array<string, mixed>>
     */
    public function similar(GrantProgram $program, string $question): array
    {
        $current = $this->current($program);
        $faqs = GrantFaq::query()->where('grant_program_id', $program->id)->get();

        $rows = $faqs->map(fn (GrantFaq $faq): array => ['checked' => true] + $this->row($faq, $current))
            // Il seguito di un'altra domanda, da solo, non si capisce.
            ->concat(GrantSpaceQuestion::query()
                ->where('grant_program_id', $program->id)->where('status', GrantSpaceQuestion::READY)->where('found', true)
                ->whereNull('follows_id')->whereNotIn('id', $faqs->pluck('grant_space_question_id')->filter()->all())
                ->latest('id')->limit(200)->get()
                ->map(fn (GrantSpaceQuestion $row): array => [
                    'id' => $row->id, 'checked' => false, 'stale' => false, 'question' => $row->question, 'answer' => (string) $row->answer,
                    'citations' => $this->mark($row->citations ?? [], $current), 'at' => $row->created_at?->toIso8601String(), 'by' => null,
                    'claims_complete' => $row->claimsComplete(),
                ]));

        return $rows
            ->map(fn (array $row): array => $row + ['score' => $this->search->likeness($question, (string) $row['question'])])
            ->filter(fn (array $row): bool => $row['score'] >= self::SIMILAR)
            ->sort(fn (array $a, array $b): int => [$b['checked'] && ! $b['stale'], $b['score']] <=> [$a['checked'] && ! $a['stale'], $a['score']])
            ->take(self::MAX_SIMILAR)->values()->all();
    }

    /**
     * Ogni fonte dice se il suo documento è ancora in vigore.
     *
     * @param  array<int, Citation>  $citations
     * @param  Collection<int, string>  $current
     * @return array<int, array<string, mixed>>
     */
    public function mark(array $citations, Collection $current): array
    {
        return array_map(fn (array $row): array => $row + ['gone' => ! $current->contains($row['kind'].$row['document_id'])], $citations);
    }

    /** @return Collection<int, string> i documenti in vigore, per esempio «ufficiale12» */
    public function current(GrantProgram $program): Collection
    {
        /** @var Collection<int, string> $keys */
        $keys = $this->materials->documents($program)
            ->map(fn (GrantProgramDocument|GrantSpaceFile $document): string => ($document instanceof GrantSpaceFile ? GrantMaterial::STUDIO : GrantMaterial::OFFICIAL).$document->id)->values();

        return $keys;
    }

    /**
     * Va ricontrollata se un documento che cita non è più in vigore, o se
     * dopo il controllo è arrivato un documento ufficiale: una rettifica può
     * cambiare anche quello che non nomina, e il tipo di un file non è certo.
     *
     * @param  Collection<int, string>  $current
     * @return array<string, mixed>
     */
    private function row(GrantFaq $faq, Collection $current): array
    {
        $known = array_map(fn (int $id): string => GrantMaterial::OFFICIAL.$id, $faq->official_document_ids);
        $citations = $this->mark($faq->citations, $current);
        $new = $current->contains(fn (string $key): bool => str_starts_with($key, GrantMaterial::OFFICIAL) && ! in_array($key, $known, true));
        $gone = in_array(true, array_map(fn (array $row): bool => $row['verified'] && $row['gone'], $citations), true);

        return [
            ...$faq->only(['id', 'question', 'answer', 'edited']),
            'citations' => $citations,
            'by' => $faq->checked_by_name,
            'at' => $faq->checked_at->toIso8601String(),
            'stale' => $new || $gone,
            'why' => match (true) {
                $gone => 'Un documento citato è stato sostituito o tolto.',
                $new => 'Dopo il controllo è arrivato un documento ufficiale nuovo.',
                default => null,
            },
        ];
    }

    private function check(GrantFaq $faq, GrantProgram $program, string $question, string $answer, User $actor): GrantFaq
    {
        $answer = trim($answer);

        $faq->fill([
            'question' => trim($question),
            'edited' => $faq->edited || $answer !== trim($faq->answer),
            'answer' => $answer,
            'citations' => $this->refresh($faq->citations, $program),
            'official_document_ids' => $program->officialDocuments()->where('is_current', true)->pluck('id')->all(),
            'checked_by' => $actor->id,
            'checked_by_name' => $actor->name,
            'checked_at' => Carbon::now(),
        ])->save();

        $this->audit->log(AuditAction::GrantFaqChecked, $faq, ['question' => $faq->question], $actor);

        return $faq;
    }

    /**
     * Le fonti nei documenti di oggi: se quello citato è stato sostituito, il
     * passaggio si cerca negli altri.
     *
     * @param  array<int, Citation>  $citations
     * @return array<int, Citation>
     *
     * @throws RuntimeException se non ne resta nessuna
     */
    private function refresh(array $citations, GrantProgram $program): array
    {
        $current = $this->current($program);
        $lost = fn (array $row): bool => ! $current->contains($row['kind'].$row['document_id']);
        $material = array_filter($citations, $lost) === [] ? null : $this->materials->read($program);

        $citations = array_map(fn (array $row): array => $material !== null && $lost($row) ? $material->relocate($row, $this->pdf) : $row, $citations);

        if (! in_array(true, array_column($citations, 'verified'), true)) {
            throw new RuntimeException('Nessuna fonte di questa risposta si ritrova nei documenti in vigore: rifai la domanda.');
        }

        return $citations;
    }
}
