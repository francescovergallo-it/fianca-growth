<?php

namespace App\Http\Controllers;

use App\Models\GrantFaq;
use App\Models\GrantProgram;
use App\Models\GrantProgramDocument;
use App\Models\GrantSpaceFile;
use App\Models\GrantSpaceQuestion;
use App\Models\User;
use App\Services\Grants\Space\DocumentPages;
use App\Services\Grants\Space\GrantFaqService;
use App\Services\Grants\Space\GrantMaterialReader;
use App\Services\Grants\Space\GrantSpaceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Lo Spazio AI dentro un bando. Solo per lo studio.
 */
class GrantSpaceController extends Controller
{
    private const SHOWN = 50;

    public function __construct(private readonly GrantSpaceService $space, private readonly GrantFaqService $faqs) {}

    public function show(Request $request, GrantProgram $grantProgram, DocumentPages $pages, GrantMaterialReader $materials): Response
    {
        Gate::authorize('view', $grantProgram);

        $user = $request->user();
        $questions = GrantSpaceQuestion::query()->with(['user:id,name', 'follows:id,question'])
            ->where('grant_program_id', $grantProgram->id)->latest('id')->limit(self::SHOWN)->get();

        $current = $this->faqs->current($grantProgram);
        $inFaqs = GrantFaq::query()->where('grant_program_id', $grantProgram->id)->whereNotNull('grant_space_question_id')->pluck('grant_space_question_id');

        return Inertia::render('Grants/Programs/Space', [
            'program' => $grantProgram->only(['id', 'name']),
            'validated' => $grantProgram->validation_state?->isValidated() ?? false,
            'documents' => $materials->documents($grantProgram)->map(fn (GrantProgramDocument|GrantSpaceFile $document): array => [
                'id' => $document->id,
                'studio' => $document instanceof GrantSpaceFile,
                'title' => $document->label(),
                'pages' => $document->pages,
                'usable' => $pages->isUsable($document),
            ])->all(),
            'questions' => $questions->map(fn (GrantSpaceQuestion $question): array => $this->row($question, $user, $current, $inFaqs))->all(),
            'faqs' => $this->faqs->rows($grantProgram),
            // Le risposte già date, quando la domanda appena scritta assomiglia a una di prima.
            'similar' => $request->session()->get('grant_space_similar', []),
            'costs' => $this->space->costs($grantProgram),
            'can' => ['write' => $user->canWrite() && (bool) config('fianca.grant_space.enabled', true), 'faq' => $user->canWrite()],
        ]);
    }

    public function ask(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('view', $grantProgram);
        $this->assertEnabled();

        $data = $request->validate([
            'question' => ['required', 'string', 'min:5', 'max:2000'],
            'scope' => ['required', Rule::in([GrantSpaceQuestion::QUICK, GrantSpaceQuestion::FULL])],
            'follows_id' => ['nullable', 'integer'],
            'anyway' => ['boolean'],
        ], [], ['question' => 'domanda']);

        $follows = isset($data['follows_id'])
            ? GrantSpaceQuestion::query()->where('grant_program_id', $grantProgram->id)->findOrFail($data['follows_id'])
            : null;

        // Il seguito di una domanda dipende da quella: cercarne di simili non ha senso.
        $similar = $follows === null && ! ($data['anyway'] ?? false) ? $this->faqs->similar($grantProgram, $data['question']) : [];

        if ($similar !== []) {
            return back()->with('grant_space_similar', $similar);
        }

        try {
            $this->space->ask($grantProgram, $request->user(), $data['question'], $data['scope'], $follows);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back();
    }

    public function destroyQuestion(Request $request, GrantProgram $grantProgram, GrantSpaceQuestion $question): RedirectResponse
    {
        Gate::authorize('view', $grantProgram);
        abort_unless($question->grant_program_id === $grantProgram->id, 404);
        abort_unless($this->mayDelete($question, $request->user()), 403);

        $question->delete();

        return back()->with('success', 'Domanda eliminata.');
    }

    public function upload(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('view', $grantProgram);
        $this->assertEnabled();

        $request->validate([
            'file' => ['required', 'file', 'mimes:pdf', 'max:12288'],
            'no_client_data' => ['accepted'],
        ], [
            'file.mimes' => 'Si caricano solo PDF.',
            'file.max' => 'Il file può arrivare a 12 MB.',
            'no_client_data.accepted' => 'Conferma che nel documento non ci sono dati di aziende o di persone.',
        ], ['file' => 'documento']);

        try {
            $document = $this->space->addFile($grantProgram, $request->file('file'), $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return $document->text_status === GrantProgramDocument::TEXT_READABLE
            ? back()->with('success', 'Documento aggiunto: da ora le risposte lo considerano.')
            : back()->with('error', 'Documento aggiunto, ma non ha testo leggibile: è una scansione, e le risposte non lo considerano.');
    }

    public function file(GrantProgram $grantProgram, GrantSpaceFile $file): StreamedResponse
    {
        Gate::authorize('view', $grantProgram);
        abort_unless($file->grant_program_id === $grantProgram->id, 404);

        $disk = Storage::disk($file->disk);
        abort_unless($disk->exists($file->path), 404);

        return $disk->response($file->path, $file->original_filename, ['Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff'], 'inline');
    }

    public function destroyFile(GrantProgram $grantProgram, GrantSpaceFile $file): RedirectResponse
    {
        Gate::authorize('view', $grantProgram);
        abort_unless($file->grant_program_id === $grantProgram->id, 404);

        $this->space->removeFile($file);

        return back()->with('success', 'Documento tolto dallo spazio.');
    }

    private function assertEnabled(): void
    {
        abort_unless((bool) config('fianca.grant_space.enabled', true), 404);
    }

    private function mayDelete(GrantSpaceQuestion $question, User $user): bool
    {
        return $user->isAdmin() || ($user->canWrite() && $question->user_id === $user->id);
    }

    /**
     * @param  Collection<int, string>  $current
     * @param  Collection<int, mixed>  $inFaqs
     * @return array<string, mixed>
     */
    private function row(GrantSpaceQuestion $question, User $user, Collection $current, Collection $inFaqs): array
    {
        $running = $question->isRunning();
        $lost = ! $running && $question->status === GrantSpaceQuestion::QUEUED;

        return [
            ...$question->only(['id', 'question', 'answer', 'found', 'scope', 'cost', 'consulted']),
            'citations' => $this->faqs->mark($question->citations ?? [], $current),
            'claims_complete' => $question->claimsComplete(),
            'in_faqs' => $inFaqs->contains($question->id),
            'can_faq' => $user->canWrite() && ! $inFaqs->contains($question->id) && $this->faqs->isProposable($question),
            'running' => $running,
            'error' => $lost ? 'La risposta si è fermata prima di finire. Puoi richiederla.' : $question->error,
            'follows' => $question->follows?->question,
            'by' => $question->user?->name,
            'at' => $question->created_at?->toIso8601String(),
            'can_delete' => ! $running && $this->mayDelete($question, $user),
        ];
    }
}
