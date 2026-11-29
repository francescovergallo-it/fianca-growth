<?php

namespace App\Http\Controllers;

use App\Enums\ClientSubRole;
use App\Enums\UserRole;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\Users\UserProvisioningService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Gestione degli inviti da parte dell'admin.
 * La registrazione pubblica è disattivata: questa è l'unica via d'ingresso
 * per i clienti, insieme alla creazione diretta dello staff da UserController.
 */
class UserInvitationController extends Controller
{
    public function store(Request $request, UserProvisioningService $provisioning)
    {
        $this->authorize('create', User::class);

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            // Stesso limite della creazione diretta: l'invito non è una
            // scorciatoia per creare un superadmin.
            'role' => [
                'required',
                Rule::in(UserRole::assignableValuesFor($request->user()?->role)),
            ],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'client_sub_role' => ['nullable', Rule::in(array_column(ClientSubRole::cases(), 'value'))],
        ]);

        $role = UserRole::from($validated['role']);

        if ($role === UserRole::Client && blank($validated['client_id'] ?? null)) {
            return back()->withErrors([
                'client_id' => 'Per un utente cliente serve indicare l\'azienda.',
            ]);
        }

        // Un utente già attivo non si invita: si modifica dalla scheda utente.
        $existing = User::query()->where('email', $validated['email'])->first();
        if ($existing !== null && $existing->hasRole()) {
            return back()->withErrors([
                'email' => 'Esiste già un utente attivo con questa email.',
            ]);
        }

        // Con l'accesso dall'hub l'invito lo manda l'hub: la persona nasce
        // lì senza password e qui resta la riga con ruolo e azienda.
        if (config('fianca.hub.accesso')) {
            $provisioning->createUser(
                data: [
                    'name' => Str::before($validated['email'], '@'),
                    'email' => $validated['email'],
                    'role' => $role,
                    'client_id' => $validated['client_id'] ?? null,
                    'client_sub_role' => $validated['client_sub_role'] ?? null,
                ],
                actor: $request->user(),
            );

            return back()->with('success', 'Invito mandato da FIANCA a '.$validated['email'].': la persona sceglie lì la sua password.');
        }

        $provisioning->invite(
            email: $validated['email'],
            role: $role,
            actor: $request->user(),
            clientId: $validated['client_id'] ?? null,
            clientSubRole: filled($validated['client_sub_role'] ?? null)
                ? ClientSubRole::from($validated['client_sub_role'])
                : null,
        );

        return back()->with('success', 'Invito inviato a '.$validated['email'].'.');
    }

    public function resend(Request $request, UserInvitation $invitation, UserProvisioningService $provisioning)
    {
        $this->authorize('create', User::class);

        if ($invitation->isAccepted()) {
            return back()->with('error', 'Invito già accettato: non va rinviato.');
        }

        // `invite` revoca i pendenti per la stessa email e ne crea uno nuovo:
        // il link precedente smette di funzionare.
        $provisioning->invite(
            email: $invitation->email,
            role: $invitation->role,
            actor: $request->user(),
            clientId: $invitation->client_id,
            clientSubRole: $invitation->client_sub_role,
        );

        return back()->with('success', 'Nuovo invito inviato a '.$invitation->email.'.');
    }

    public function destroy(UserInvitation $invitation, UserProvisioningService $provisioning)
    {
        $this->authorize('create', User::class);

        if ($invitation->isAccepted()) {
            return back()->with('error', 'Invito già accettato: non si può annullare.');
        }

        $provisioning->revoke($invitation);

        return back()->with('success', 'Invito annullato.');
    }
}
