<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureHubSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class PasswordController extends Controller
{
    /**
     * Pagina di cambio password obbligatorio al primo accesso.
     * Vedi App\Http\Middleware\ForcePasswordChange.
     */
    public function change(): Response
    {
        return Inertia::render('Auth/ChangePassword');
    }

    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();

        // Con l'hub acceso la password locale la cambia solo il cliente locale:
        // lo staff la rimette sull'hub. Oggi una riga dell'hub ha password nulla
        // e `current_password` fallirebbe comunque, ma il confine va detto, non
        // lasciato a un effetto collaterale: la rotta è registrata per tutti.
        abort_if(
            config('fianca.hub.accesso') && ! $user->isLocalClient(),
            403,
            'Con l\'accesso FIANCA la password si cambia sul cruscotto FIANCA.'
        );

        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $wasForced = (bool) $user->must_change_password;

        $clienteLocale = config('fianca.hub.accesso') && $user->isLocalClient();

        // `sessioni_valide_da` è guarded: si scrive con forceFill, come
        // altrove (HubAuthenticator, le revoche).
        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'must_change_password' => false,
            // Cliente locale: il cambio password chiude le altre sessioni
            // aperte. La sessione corrente sopravvive perché subito sotto le
            // ridiamo l'ora d'accesso, non anteriore alla revoca.
            ...($clienteLocale ? ['sessioni_valide_da' => now()] : []),
        ])->save();

        if ($clienteLocale) {
            $request->session()->put(EnsureHubSession::ACCESSO_LOCALE_AT, now()->getTimestamp());
        }

        if ($wasForced) {
            return redirect()
                ->route($user->isClientUser() ? 'client-area.index' : 'dashboard')
                ->with('success', 'Password aggiornata.');
        }

        return back();
    }
}
