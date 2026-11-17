<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Http\Middleware\EnsureTwoFactor;
use App\Services\Audit\AuditLogger;
use App\Services\Users\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Secondo fattore: configurazione, verifica, codici di recupero.
 *
 * I codici di recupero compaiono **una volta sola**, subito dopo la
 * conferma, e passano dalla sessione (`flash`) invece di essere ri-letti dal
 * database: a database sono hashati, quindi non si possono ri-mostrare. È
 * voluto — un codice di recupero vale una password, e una password che si può
 * rileggere in qualsiasi momento dal pannello non è un secondo fattore.
 */
class TwoFactorController extends Controller
{
    /** Tentativi di codice al minuto, per utente. */
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Pagina di configurazione: QR, segreto, campo del codice.
     */
    public function enroll(Request $request): Response
    {
        $user = $request->user();

        // Un segreto si genera solo se non ce n'è già uno in attesa:
        // rigenerarlo a ogni ricarica della pagina invaliderebbe il QR che
        // l'utente ha appena inquadrato.
        if (blank($user->two_factor_secret) || $user->hasTwoFactorEnabled()) {
            if ($user->hasTwoFactorEnabled()) {
                return Inertia::render('Auth/TwoFactorEnroll', [
                    'alreadyEnabled' => true,
                    'remainingRecoveryCodes' => $this->twoFactor->remainingRecoveryCodes($user),
                    'recoveryCodes' => $request->session()->get('two_factor_recovery_codes'),
                    'isRequired' => $user->mustUseTwoFactor(),
                ]);
            }

            $this->twoFactor->startEnrollment($user);
            $user->refresh();
        }

        return Inertia::render('Auth/TwoFactorEnroll', [
            'alreadyEnabled' => false,
            'qrCode' => $this->twoFactor->qrCodeSvg($user),
            'secret' => $this->twoFactor->formattedSecret($user),
            'isRequired' => $user->mustUseTwoFactor(),
            'recoveryCodes' => null,
            'remainingRecoveryCodes' => 0,
        ]);
    }

    /**
     * Rigenera il segreto: serve a chi ha cambiato telefono a metà
     * configurazione.
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        abort_if($user->hasTwoFactorEnabled(), 403);

        $this->twoFactor->startEnrollment($user);

        return back();
    }

    /**
     * Conferma l'attivazione e mostra i codici di recupero.
     */
    public function confirm(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20'],
        ]);

        $this->assertWithinRateLimit($request);

        try {
            $codes = $this->twoFactor->confirm($user, $validated['code']);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['code' => $exception->getMessage()]);
        }

        // Da qui in poi la sessione è confermata: senza, l'utente appena
        // configurato verrebbe dirottato subito sulla pagina del codice.
        $request->session()->put(EnsureTwoFactor::SESSION_KEY, now()->toDateTimeString());

        return redirect()
            ->route('two-factor.enroll')
            ->with('two_factor_recovery_codes', $codes);
    }

    /**
     * Pagina del codice, al login.
     */
    public function challenge(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        if (! $user->hasTwoFactorEnabled()) {
            return redirect()->route('dashboard');
        }

        if ($request->session()->has(EnsureTwoFactor::SESSION_KEY)) {
            return redirect()->intended(route('dashboard'));
        }

        return Inertia::render('Auth/TwoFactorChallenge', [
            'remainingRecoveryCodes' => $this->twoFactor->remainingRecoveryCodes($user),
        ]);
    }

    public function verify(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20'],
        ]);

        $this->assertWithinRateLimit($request);

        if (! $this->twoFactor->verify($user, $validated['code'])) {
            /*
             * Un codice errato si registra.
             *
             * È un'azione marcata come sensibile: un tentativo isolato è un
             * errore di battitura, dieci di seguito sono un attacco su una
             * password già in mano a qualcuno.
             */
            $this->audit->log(
                action: AuditAction::TwoFactorChallengeFailed,
                subject: $user,
                meta: ['email' => $user->email, 'ip' => $request->ip()],
                actor: $user,
            );

            throw ValidationException::withMessages([
                'code' => 'Codice non valido. Se non hai il telefono, usa un codice di recupero.',
            ]);
        }

        $request->session()->put(EnsureTwoFactor::SESSION_KEY, now()->toDateTimeString());

        // La sessione si rigenera: un identificativo di sessione ottenuto
        // prima del secondo fattore non deve restare valido dopo.
        $request->session()->regenerate();
        $request->session()->put(EnsureTwoFactor::SESSION_KEY, now()->toDateTimeString());

        return redirect()->intended(route('dashboard'));
    }

    /**
     * Rigenera i codici di recupero, invalidando i precedenti.
     */
    public function regenerateRecoveryCodes(Request $request): RedirectResponse
    {
        try {
            $codes = $this->twoFactor->regenerateRecoveryCodes($request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('two_factor_recovery_codes', $codes);
    }

    /**
     * Disattiva il secondo fattore sul proprio account.
     *
     * Chiede la password: senza, chi si siede davanti a un computer lasciato
     * aperto disattiverebbe la misura con un clic.
     *
     * Per chi ha il 2FA obbligatorio non si disattiva: si può solo
     * riconfigurare su un altro telefono.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();

        $request->validate(['password' => ['required', 'current_password']]);

        if ($user->mustUseTwoFactor()) {
            return back()->with(
                'error',
                'Il secondo fattore è obbligatorio per il tuo ruolo: non si può disattivare. '
                .'Se hai cambiato telefono, riconfiguralo da questa pagina.'
            );
        }

        $this->twoFactor->disable($user, $user);

        $request->session()->forget(EnsureTwoFactor::SESSION_KEY);

        return back()->with('success', 'Secondo fattore disattivato.');
    }

    /**
     * Limite di tentativi.
     *
     * Per utente e non per IP: l'attacco che conta è su un account preciso,
     * e un limite per IP si aggira con una rete di uscita diversa.
     */
    private function assertWithinRateLimit(Request $request): void
    {
        $key = '2fa:'.$request->user()->id;

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'code' => sprintf(
                    'Troppi tentativi. Riprova fra %d secondi.',
                    RateLimiter::availableIn($key)
                ),
            ]);
        }

        RateLimiter::hit($key, 60);
    }
}
