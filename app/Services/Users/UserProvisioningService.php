<?php

namespace App\Services\Users;

use App\Enums\AuditAction;
use App\Enums\ClientSubRole;
use App\Enums\UserRole;
use App\Mail\UserInvitationMail;
use App\Models\ClientUserAssignment;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Unico punto di creazione degli utenti.
 *
 * Isolato in un service perché in futuro gli account potranno arrivare
 * dall'hub FIANCA (SSO o provisioning centralizzato): si sostituisce questa
 * classe senza toccare i controller. Vedi docs/TODO_HUB_FIANCA.md.
 */
class UserProvisioningService
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * Creazione diretta di un utente dello staff da parte dell'admin.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, int>  $clientIds  Clienti da assegnare a editor e viewer.
     */
    public function createUser(array $data, User $actor, array $clientIds = []): User
    {
        $user = DB::transaction(function () use ($data, $actor, $clientIds): User {
            $role = $data['role'] instanceof UserRole
                ? $data['role']
                : UserRole::from((string) $data['role']);

            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'role' => $role,
                'client_id' => $role === UserRole::Client ? ($data['client_id'] ?? null) : null,
                'client_sub_role' => $role === UserRole::Client ? ($data['client_sub_role'] ?? null) : null,
                'must_change_password' => (bool) ($data['must_change_password'] ?? false),
            ]);

            $this->syncAssignedClients($user, $clientIds, $actor);

            return $user;
        });

        $this->audit->log(
            action: AuditAction::UserCreated,
            subject: $user,
            meta: [
                'role' => $user->role?->value,
                'assigned_clients' => count($clientIds),
            ],
            actor: $actor,
        );

        return $user;
    }

    /**
     * Aggiorna ruolo, dati e assegnazioni di un utente esistente.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, int>|null  $clientIds  null = non toccare le assegnazioni.
     */
    public function updateUser(User $user, array $data, User $actor, ?array $clientIds = null): User
    {
        $previousRole = $user->role;

        $user = DB::transaction(function () use ($user, $data, $actor, $clientIds): User {
            $role = $data['role'] instanceof UserRole
                ? $data['role']
                : UserRole::from((string) $data['role']);

            $attributes = [
                'name' => $data['name'],
                'email' => $data['email'],
                'role' => $role,
                'client_id' => $role === UserRole::Client ? ($data['client_id'] ?? null) : null,
                'client_sub_role' => $role === UserRole::Client ? ($data['client_sub_role'] ?? null) : null,
            ];

            if (filled($data['password'] ?? null)) {
                $attributes['password'] = Hash::make($data['password']);
                $attributes['must_change_password'] = true;
            }

            $user->update($attributes);

            // Solo editor e viewer hanno assegnazioni: cambiando ruolo le
            // vecchie vanno rimosse, altrimenti restano appese inutilmente.
            if (! $role->isScopedToAssignments()) {
                $user->clientAssignments()->delete();
            } elseif ($clientIds !== null) {
                $this->syncAssignedClients($user, $clientIds, $actor);
            }

            return $user;
        });

        // Il cambio di ruolo è un'azione sensibile: ha una voce dedicata nel
        // registro, distinta dalla modifica dei soli dati.
        if ($previousRole !== $user->role) {
            $this->audit->log(
                action: AuditAction::UserRoleChanged,
                subject: $user,
                meta: [
                    'from' => $previousRole?->value,
                    'to' => $user->role?->value,
                ],
                actor: $actor,
            );
        } else {
            $this->audit->log(
                action: AuditAction::UserUpdated,
                subject: $user,
                actor: $actor,
            );
        }

        if ($clientIds !== null && $user->role?->isScopedToAssignments()) {
            $this->audit->log(
                action: AuditAction::UserClientsAssigned,
                subject: $user,
                meta: ['client_ids' => array_values(array_map('intval', $clientIds))],
                actor: $actor,
            );
        }

        return $user;
    }

    /**
     * Crea un invito e manda l'email con il link firmato.
     *
     * Per editor e viewer le assegnazioni dei clienti si impostano dopo
     * l'attivazione, dalla scheda utente: un invito non le porta con sé.
     */
    public function invite(
        string $email,
        UserRole $role,
        User $actor,
        ?int $clientId = null,
        ?ClientSubRole $clientSubRole = null,
    ): UserInvitation {
        $plainToken = Str::random(64);
        $hours = (int) config('fianca.invitations.expires_hours', 72);

        $invitation = DB::transaction(function () use ($email, $role, $actor, $clientId, $clientSubRole, $plainToken, $hours): UserInvitation {
            // Gli inviti pendenti per la stessa email vengono revocati:
            // resta valido solo il più recente.
            UserInvitation::query()
                ->pending()
                ->where('email', $email)
                ->update(['revoked_at' => now()]);

            return UserInvitation::create([
                'email' => $email,
                'role' => $role,
                'client_id' => $role === UserRole::Client ? $clientId : null,
                'client_sub_role' => $role === UserRole::Client ? $clientSubRole : null,
                'token_hash' => hash('sha256', $plainToken),
                'expires_at' => now()->addHours($hours),
                'invited_by' => $actor->id,
            ]);
        });

        Mail::to($email)->send(new UserInvitationMail(
            invitation: $invitation,
            acceptUrl: $this->buildAcceptUrl($invitation, $plainToken),
            invitedByName: (string) $actor->name,
        ));

        $this->audit->log(
            action: AuditAction::InvitationSent,
            subject: $invitation,
            meta: [
                'email' => $email,
                'role' => $role->value,
                'expires_at' => $invitation->expires_at->toIso8601String(),
            ],
            actor: $actor,
            clientId: $invitation->client_id,
        );

        return $invitation;
    }

    /**
     * Imposta la password al primo accesso e crea (o riattiva) l'utente.
     */
    public function acceptInvitation(UserInvitation $invitation, string $plainToken, string $password): User
    {
        abort_unless($invitation->isUsableWith($plainToken), 403, 'Invito non più valido.');

        $user = DB::transaction(function () use ($invitation, $password): User {
            $user = User::query()->where('email', $invitation->email)->first();

            if ($user === null) {
                $user = User::create([
                    'name' => Str::before($invitation->email, '@'),
                    'email' => $invitation->email,
                    'password' => Hash::make($password),
                    'role' => $invitation->role,
                    'client_id' => $invitation->client_id,
                    'client_sub_role' => $invitation->client_sub_role,
                    'must_change_password' => false,
                ]);
            } else {
                $user->update([
                    'password' => Hash::make($password),
                    'role' => $invitation->role,
                    'client_id' => $invitation->client_id,
                    'client_sub_role' => $invitation->client_sub_role,
                    'must_change_password' => false,
                ]);
            }

            $invitation->update([
                'accepted_at' => now(),
                'accepted_user_id' => $user->id,
            ]);

            return $user;
        });

        $this->audit->log(
            action: AuditAction::InvitationAccepted,
            subject: $invitation,
            meta: ['role' => $invitation->role->value],
            actor: $user,
            clientId: $invitation->client_id,
        );

        return $user;
    }

    public function revoke(UserInvitation $invitation): void
    {
        if ($invitation->isAccepted()) {
            return;
        }

        $invitation->update(['revoked_at' => now()]);

        $this->audit->log(
            action: AuditAction::InvitationRevoked,
            subject: $invitation,
            meta: ['email' => $invitation->email],
            clientId: $invitation->client_id,
        );
    }

    /**
     * Sostituisce l'elenco dei clienti assegnati.
     *
     * @param  array<int, int>  $clientIds
     */
    public function syncAssignedClients(User $user, array $clientIds, User $actor): void
    {
        if (! $user->role?->isScopedToAssignments()) {
            $user->clientAssignments()->delete();

            return;
        }

        $clientIds = array_values(array_unique(array_map('intval', $clientIds)));

        $user->clientAssignments()->whereNotIn('client_id', $clientIds ?: [0])->delete();

        foreach ($clientIds as $clientId) {
            ClientUserAssignment::query()->firstOrCreate([
                'user_id' => $user->id,
                'client_id' => $clientId,
            ], [
                'assigned_by' => $actor->id,
            ]);
        }
    }

    private function buildAcceptUrl(UserInvitation $invitation, string $plainToken): string
    {
        // Il link è firmato e scade: anche se il token finisse in un log,
        // oltre la scadenza non è più utilizzabile.
        return URL::temporarySignedRoute(
            'invitations.accept',
            $invitation->expires_at,
            [
                'invitation' => $invitation->id,
                'token' => $plainToken,
            ]
        );
    }
}
