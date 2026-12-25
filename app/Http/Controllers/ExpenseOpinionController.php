<?php

namespace App\Http\Controllers;

use App\Models\ExpenseOpinion;
use App\Models\GrantProgram;
use App\Models\MessageThread;
use App\Services\Ai\Exceptions\AiGatewayException;
use App\Services\Grants\Opinions\ExpenseOpinionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Il parere su una spesa, lato studio: la bozza e la nota per il bando.
 *
 * La risposta al cliente passa dalla conversazione, non da qui.
 */
class ExpenseOpinionController extends Controller
{
    public function __construct(private readonly ExpenseOpinionService $opinions) {}

    public function draft(Request $request, MessageThread $messageThread): RedirectResponse
    {
        $opinion = $this->opinionFor($request, $messageThread);
        $data = $request->validate(['with' => ['required', Rule::in(['regole', 'ai'])]]);

        try {
            $data['with'] === 'ai'
                ? $this->opinions->prepareWithAi($opinion, $request->user())
                : $this->opinions->prepare($opinion);
        } catch (AiGatewayException|RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Bozza pronta: leggi le fonti e correggila prima di inviarla.');
    }

    public function proposeNote(Request $request, MessageThread $messageThread): RedirectResponse
    {
        $opinion = $this->opinionFor($request, $messageThread);
        $data = $request->validate(['note' => ['required', 'string', 'min:10', 'max:2000']], [], ['note' => 'nota']);

        try {
            $added = $this->opinions->proposeNote($opinion, $data['note'], $request->user());
        } catch (RuntimeException $exception) {
            return back()->withErrors(['note' => $exception->getMessage()]);
        }

        return back()->with('success', $added
            ? 'Nota aggiunta al bando.'
            : 'Nota proposta: la aggiunge al bando un amministratore, dalla pagina del bando.');
    }

    public function addNote(Request $request, GrantProgram $grantProgram, ExpenseOpinion $opinion): RedirectResponse
    {
        $this->assertPending($grantProgram, $opinion);

        try {
            $this->opinions->addNote($opinion, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Nota aggiunta al bando.');
    }

    public function discardNote(GrantProgram $grantProgram, ExpenseOpinion $opinion): RedirectResponse
    {
        $this->assertPending($grantProgram, $opinion);
        $opinion->update(['program_note_status' => ExpenseOpinion::NOTE_DISCARDED]);

        return back()->with('success', 'Proposta scartata: il bando non è cambiato.');
    }

    private function assertPending(GrantProgram $program, ExpenseOpinion $opinion): void
    {
        Gate::authorize('update', $program);
        abort_unless($opinion->grant_program_id === $program->id && $opinion->program_note_status === ExpenseOpinion::NOTE_PROPOSED, 404);
    }

    /** Una conversazione che questa persona non vede, qui non esiste. */
    private function opinionFor(Request $request, MessageThread $thread): ExpenseOpinion
    {
        abort_unless(MessageThread::query()->visibleTo($request->user())->whereKey($thread->id)->exists(), 404);

        return $thread->opinion ?? abort(404);
    }
}
