<?php

namespace App\Http\Controllers;

use App\Models\GrantFaq;
use App\Models\GrantProgram;
use App\Models\GrantSpaceQuestion;
use App\Services\Grants\Space\GrantFaqService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * Le domande frequenti di un bando: le vede tutto lo studio, le cura chi scrive.
 */
class GrantFaqController extends Controller
{
    public function __construct(private readonly GrantFaqService $faqs) {}

    public function store(Request $request, GrantProgram $grantProgram, GrantSpaceQuestion $question): RedirectResponse
    {
        Gate::authorize('view', $grantProgram);
        abort_unless($question->grant_program_id === $grantProgram->id, 404);
        $data = $this->validated($request);

        try {
            $this->faqs->add($question, $data['question'], $data['answer'], $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Risposta aggiunta alle domande frequenti del bando.');
    }

    public function update(Request $request, GrantProgram $grantProgram, GrantFaq $faq): RedirectResponse
    {
        Gate::authorize('view', $grantProgram);
        abort_unless($faq->grant_program_id === $grantProgram->id, 404);
        $data = $this->validated($request);

        try {
            $this->faqs->update($faq, $grantProgram, $data['question'], $data['answer'], $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Domanda frequente ricontrollata.');
    }

    public function destroy(Request $request, GrantProgram $grantProgram, GrantFaq $faq): RedirectResponse
    {
        Gate::authorize('view', $grantProgram);
        abort_unless($faq->grant_program_id === $grantProgram->id, 404);

        $this->faqs->remove($faq, $request->user());

        return back()->with('success', 'Domanda tolta dalle domande frequenti.');
    }

    /** @return array{question: string, answer: string} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'min:5', 'max:2000'],
            'answer' => ['required', 'string', 'min:2', 'max:20000'],
            'checked' => ['accepted'],
            'no_client_data' => ['accepted'],
        ], [
            'checked.accepted' => 'Conferma di aver controllato la risposta sui documenti del bando.',
            'no_client_data.accepted' => 'Conferma che non ci sono dati di aziende o di persone.',
        ], ['question' => 'domanda', 'answer' => 'risposta']);

        return ['question' => $data['question'], 'answer' => $data['answer']];
    }
}
