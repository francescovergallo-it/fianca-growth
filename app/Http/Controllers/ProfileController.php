<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\Grants\Validation\GrantValidationService;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
            // Il cliente locale NON è sull'hub: cambia la password qui, non su
            // FIANCA. Senza questo flag la pagina gli mostrerebbe i rimandi al
            // cruscotto, che non lo riguardano.
            'clienteLocale' => (bool) $request->user()?->isLocalClient(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        /*
         * Un checkbox assente dal form non e' «false».
         *
         * `nullable|boolean` lascia passare l'assenza, e riempire il modello
         * con un null trasformerebbe «questo form non riguarda la
         * preferenza» in «disattivala». Si tocca solo se e' stata inviata.
         */
        if (! array_key_exists('email_digest_enabled', $validated)) {
            unset($validated['email_digest_enabled']);
        } else {
            $validated['email_digest_enabled'] = (bool) $validated['email_digest_enabled'];
        }

        $request->user()->fill($validated);

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request, GrantValidationService $validation): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        $validation->assertNotLastValidator($user, 'password');

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
