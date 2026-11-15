<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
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
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $user = $request->user();
        $wasForced = (bool) $user->must_change_password;

        $user->update([
            'password' => Hash::make($validated['password']),
            'must_change_password' => false,
        ]);

        if ($wasForced) {
            return redirect()
                ->route($user->isClientUser() ? 'client-area.index' : 'dashboard')
                ->with('success', 'Password aggiornata.');
        }

        return back();
    }
}
