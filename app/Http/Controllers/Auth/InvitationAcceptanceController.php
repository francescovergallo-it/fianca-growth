<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureHubSession;
use App\Models\UserInvitation;
use App\Services\Users\UserProvisioningService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Accettazione di un invito: il cliente (o lo staff invitato) imposta la
 * propria password al primo accesso.
 *
 * La rotta è protetta dal middleware `signed` (il link scade) e il token in
 * chiaro viene confrontato con l'hash salvato: l'invito è monouso.
 */
class InvitationAcceptanceController extends Controller
{
    public function create(Request $request, UserInvitation $invitation): Response
    {
        $this->abortIfNotUsable($invitation, (string) $request->query('token'));

        return Inertia::render('Auth/AcceptInvitation', [
            'email' => $invitation->email,
            'roleLabel' => $invitation->role->label(),
            'companyName' => $invitation->client?->company_name,
            // La firma vale per questa URL: il form rimanda qui in POST.
            'acceptUrl' => $request->fullUrl(),
        ]);
    }

    public function store(
        Request $request,
        UserInvitation $invitation,
        UserProvisioningService $provisioning
    ): RedirectResponse {
        $token = (string) $request->query('token');
        $this->abortIfNotUsable($invitation, $token);

        $validated = $request->validate([
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = $provisioning->acceptInvitation($invitation, $token, $validated['password']);

        Auth::login($user);
        $request->session()->regenerate();

        // Cliente locale: EnsureHubSession non ha un gettone hub da cui leggere
        // l'ora d'accesso, quindi gliela diamo qui (per il confronto con
        // un'eventuale revoca).
        if ($user->isLocalClient()) {
            $request->session()->put(EnsureHubSession::ACCESSO_LOCALE_AT, now()->getTimestamp());
        }

        return redirect()->intended(
            $user->isClientUser() ? route('client-area.index') : route('dashboard')
        )->with('success', 'Accesso attivato. Benvenuto in '.config('app.name').'.');
    }

    private function abortIfNotUsable(UserInvitation $invitation, string $token): void
    {
        // Messaggi distinti ma senza rivelare se l'email esiste a sistema.
        if ($invitation->isAccepted()) {
            abort(403, 'Questo invito è già stato utilizzato.');
        }

        if ($invitation->isRevoked()) {
            abort(403, 'Questo invito è stato annullato.');
        }

        if ($invitation->isExpired()) {
            abort(403, 'Questo invito è scaduto. Chiedi allo studio un nuovo link.');
        }

        abort_unless($invitation->isUsableWith($token), 403, 'Invito non valido.');
    }
}
