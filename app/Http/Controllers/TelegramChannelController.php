<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramLinkService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * La pagina da cui si collega il proprio canale Telegram.
 *
 * Il codice si genera **qui**, da una sessione già autenticata con password e
 * secondo fattore: è ciò che rende l'autorizzazione del canale derivata da un
 * accesso forte invece che sostitutiva. Il bot non può creare un collegamento
 * da solo.
 *
 * Ogni utente gestisce il proprio canale e nessun altro: non esiste una rotta
 * per collegare la chat di qualcun altro. La revoca di un terzo sta nel
 * pannello Utenti, che è dove stanno gli interventi dell'amministratore.
 */
class TelegramChannelController extends Controller
{
    public function __construct(
        private readonly TelegramLinkService $links,
        private readonly TelegramClient $client,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $link = $this->links->linkOf($user);

        return Inertia::render('Assistant/Telegram', [
            'channel' => [
                'configured' => $this->links->isEnabled(),
                'allowed' => $this->links->mayUseChannel($user),

                // Il motivo del rifiuto va detto: «non disponibile» manda a
                // cercare un guasto che non c'è.
                'reason' => $this->reason($user),

                'reconfirm_days' => (int) config('telegram.enrolment.reconfirm_days', 90),
                'code_ttl_minutes' => (int) config('telegram.enrolment.code_ttl_minutes', 10),
            ],

            'link' => $link === null ? null : [
                'linked' => $link->isActive(),
                'expired' => $link->isExpired(),
                'chat_username' => $link->chat_username,
                'linked_at' => $link->linked_at?->toDateTimeString(),
                'confirmed_until' => $link->confirmed_until?->toDateString(),
                'days_left' => $link->daysLeft(),
                'last_message_at' => $link->last_message_at?->toDateTimeString(),
                'messages_count' => $link->messages_count,
                'has_pending_code' => $link->hasPendingCode(),
            ],

            // Mostrato una volta sola, dopo la generazione.
            'code' => $request->session()->get('telegram_code'),

            'testResult' => $request->session()->get('telegram_test'),
        ]);
    }

    /**
     * Genera il codice monouso.
     *
     * Passa dalla sessione flash e non da una proprietà del modello: a
     * database resta solo l'hash, e un codice che si può rileggere da una
     * pagina ricaricata non è monouso.
     */
    public function store(Request $request): RedirectResponse
    {
        try {
            $codice = $this->links->startEnrolment($request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()
            ->with('telegram_code', $codice)
            ->with('success', 'Codice generato: mandalo al bot entro '
                .(int) config('telegram.enrolment.code_ttl_minutes', 10).' minuti.');
    }

    /**
     * Rinnova la conferma di un canale attivo.
     */
    public function reconfirm(Request $request): RedirectResponse
    {
        if (! $this->links->reconfirm($request->user())) {
            return back()->with('error', 'Nessun canale da riconfermare.');
        }

        return back()->with('success', sprintf(
            'Canale riconfermato per altri %d giorni.',
            (int) config('telegram.enrolment.reconfirm_days', 90)
        ));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $revocato = $this->links->revoke(
            $request->user(),
            $request->user(),
            'revoca dal proprio profilo'
        );

        return back()->with(
            $revocato ? 'success' : 'error',
            $revocato
                ? 'Canale scollegato. Per riaprirlo serve un codice nuovo.'
                : 'Nessun canale collegato.'
        );
    }

    /**
     * Prova del token del bot.
     */
    public function test(Request $request): RedirectResponse
    {
        return back()->with('telegram_test', $this->client->testConnection());
    }

    private function reason(User $user): ?string
    {
        if (! $this->links->isEnabled()) {
            return 'Il canale Telegram non è attivo: serve il token del bot nelle '
                .'variabili d\'ambiente.';
        }

        if ($user->isClientUser()) {
            return 'Il canale è riservato allo staff. Un accesso da Telegram all\'Area '
                .'Cliente avrebbe un\'autenticazione più debole di quella del sito.';
        }

        if (! $user->hasTwoFactorEnabled()) {
            return 'Serve il secondo fattore attivo: il canale Telegram deriva la propria '
                .'autorizzazione da un accesso forte, non lo sostituisce.';
        }

        return null;
    }
}
