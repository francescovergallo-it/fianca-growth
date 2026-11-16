<?php

namespace App\Http\Controllers\ClientArea;

use App\Enums\ClientAreaTextKind;
use App\Http\Controllers\Controller;
use App\Models\ClientAreaText;
use App\Services\ClientArea\ClientAreaTextService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Informativa privacy e consenso al trattamento tramite AI.
 *
 * Una pagina, due atti distinti, e la distinzione è il punto:
 *
 * - l'**informativa** è una presa d'atto dovuta dal titolare. Può impedire di
 *   proseguire finché non è stata vista, e il bottone dice «Ho letto», non
 *   «Acconsento»: non c'è niente a cui acconsentire;
 * - il **consenso AI** è una scelta. Non blocca nulla, si può dire no, e si
 *   può cambiare idea in qualsiasi momento. Un consenso necessario per usare
 *   il servizio non sarebbe liberamente prestato e quindi non sarebbe valido.
 *
 * Il consenso del cliente aggiorna anche `clients.ai_processing_consent`, che
 * è il flag che abilita davvero le elaborazioni: tenerli separati vorrebbe
 * dire che il cliente acconsente e il sistema non se ne accorge.
 */
class PrivacyController extends Controller
{
    public function __construct(private readonly ClientAreaTextService $texts) {}

    public function show(Request $request): Response
    {
        $user = $request->user();

        $privacy = $this->texts->currentVersion(ClientAreaTextKind::Privacy);
        $aiConsent = $this->texts->currentVersion(ClientAreaTextKind::ConsensoAi);

        return Inertia::render('ClientArea/Privacy', [
            'companyName' => $user->client->company_name ?? null,

            'privacy' => $privacy === null ? null : $this->payload($privacy, $request),
            'aiConsent' => $aiConsent === null ? null : $this->payload($aiConsent, $request),

            // Lo stato effettivo del trattamento AI sull'azienda: è quello
            // che conta, e il cliente ha diritto di vederlo.
            'aiProcessingActive' => (bool) ($user->client->ai_processing_consent ?? false),

            // Se è pendente, la pagina non mostra i link di navigazione: il
            // cliente è qui perché deve leggere, non perché ha scelto.
            'isBlocking' => $this->texts->pendingPrivacyFor($user) !== null,

            'ownerCompany' => [
                'display_name' => (string) config('owner_company.display_name', ''),
                'email' => (string) config('owner_company.email', ''),
                'pec' => (string) config('owner_company.pec', ''),
            ],
        ]);
    }

    /**
     * Registra la presa d'atto dell'informativa.
     */
    public function acknowledge(Request $request): RedirectResponse
    {
        $user = $request->user();

        $privacy = $this->texts->currentVersion(ClientAreaTextKind::Privacy);

        if ($privacy === null) {
            // Nessuna informativa pubblicata: non c'è niente da accettare, e
            // non si registra una presa d'atto di un testo che non esiste.
            return redirect()->route('client-area.index');
        }

        // La presa d'atto non ammette «no»: non è un consenso. Chi non
        // intende prenderne atto non prosegue, ed è l'unica risposta
        // coerente con un obbligo informativo.
        $this->texts->recordDecision($privacy, $user, true);

        return redirect()
            ->route('client-area.index')
            ->with('success', 'Grazie. Trovate sempre l\'informativa nella pagina Privacy.');
    }

    /**
     * Registra o revoca il consenso al trattamento tramite AI.
     */
    public function updateAiConsent(Request $request): RedirectResponse
    {
        $user = $request->user();
        $client = $user->client;

        abort_if($client === null, 403);

        $validated = $request->validate([
            'consent' => ['required', 'boolean'],
        ]);

        $text = $this->texts->currentVersion(ClientAreaTextKind::ConsensoAi);

        if ($text === null) {
            return back()->with(
                'error',
                'Il testo del consenso non è ancora pubblicato: non si può raccogliere una decisione su un testo che non c\'è.'
            );
        }

        try {
            $this->texts->recordDecision($text, $user, (bool) $validated['consent']);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        /*
         * Il flag sull'azienda segue la decisione.
         *
         * `ai_processing_consent_by` registra l'utente cliente che ha deciso:
         * fino a oggi quel campo conteneva sempre un operatore dello studio,
         * e la differenza fra «lo studio ha registrato il consenso» e «il
         * cliente lo ha dato» è esattamente quello che serve dimostrare.
         */
        if ($validated['consent']) {
            $client->grantAiConsent($user, sprintf(
                'Consenso prestato dal cliente nell\'Area Cliente (testo v%s).',
                $text->version
            ));
        } else {
            $client->revokeAiConsent($user, sprintf(
                'Consenso revocato dal cliente nell\'Area Cliente (testo v%s).',
                $text->version
            ));
        }

        return back()->with(
            'success',
            $validated['consent']
                ? 'Consenso registrato. Potete revocarlo in qualsiasi momento da questa pagina.'
                : 'Consenso revocato. Non useremo strumenti di intelligenza artificiale sui vostri documenti.'
        );
    }

    /**
     * Il testo e la decisione dell'utente su quel testo.
     *
     * Allowlist come il resto dell'Area Cliente: esce il testo, la versione e
     * la data della decisione. Non escono `created_by` né l'elenco di chi
     * altro ha accettato.
     *
     * @return array<string, mixed>
     */
    private function payload(ClientAreaText $text, Request $request): array
    {
        $decision = $this->texts->decisionFor($text, $request->user());

        return [
            'id' => $text->id,
            'title' => $text->title,
            'body' => $text->body,
            'version' => $text->version,
            'published_at' => $text->published_at?->toDateString(),
            'decision' => $decision?->decision,
            'decided_at' => $decision?->decided_at->toDateString(),
        ];
    }
}
