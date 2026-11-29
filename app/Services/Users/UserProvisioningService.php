<?php

namespace App\Services\Users;

use App\Enums\AuditAction;
use App\Enums\ClientSubRole;
use App\Enums\UserRole;
use App\Mail\AccountSetupMail;
use App\Mail\UserInvitationMail;
use App\Models\Client;
use App\Models\ClientUserAssignment;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\Audit\AuditLogger;
use App\Services\Hub\HubClient;
use App\Services\Hub\HubPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Unico punto di creazione degli utenti.
 *
 * Isolato in un service perché in futuro gli account potranno arrivare
 * dall'hub FIANCA (SSO o provisioning centralizzato): si sostituisce questa
 * classe senza toccare i controller. Vedi docs/TODO_HUB_FIANCA.md.
 */
class UserProvisioningService
{
    public function __construct(
        private AuditLogger $audit,
        private HubPeople $hubPersone,
    ) {}

    /**
     * Con l'accesso dall'hub acceso le persone nascono sull'hub: Growth
     * chiede l'invito, l'hub crea l'utenza senza password e manda alla
     * persona il link per sceglierla. Qui resta la riga locale con il ruolo,
     * lo studio, l'azienda e le assegnazioni: quello che è di Growth.
     */
    private function viaHub(): bool
    {
        return (bool) config('fianca.hub.accesso');
    }

    /**
     * Creazione diretta di un utente dello staff da parte dell'admin.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, int>  $clientIds  Clienti da assegnare a editor e viewer.
     */
    public function createUser(array $data, User $actor, array $clientIds = []): User
    {
        $hubUtenteId = null;
        if ($this->viaHub()) {
            $ruolo = $data['role'] instanceof UserRole ? $data['role']->value : (string) $data['role'];
            $hubUtenteId = $this->hubPersone->invita((string) $data['name'], (string) $data['email'], $ruolo)['id'];
        }

        $user = DB::transaction(function () use ($data, $actor, $clientIds, $hubUtenteId): User {
            $role = $data['role'] instanceof UserRole
                ? $data['role']
                : UserRole::from((string) $data['role']);

            $clientId = $role === UserRole::Client ? ($data['client_id'] ?? null) : null;

            if ($hubUtenteId !== null) {
                // La persona può già esistere qui (aveva un altro ruolo, o
                // l'invito è stato rimandato): la chiave è l'id dell'hub.
                $user = User::withoutGlobalScopes()->where('hub_utente_id', $hubUtenteId)->first() ?? new User;
                $user->forceFill([
                    'hub_utente_id' => $hubUtenteId,
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'password' => $user->exists ? $user->password : null,
                    'role' => $role,
                    'tenant_id' => $this->tenantFor($actor, $clientId),
                    'client_id' => $clientId,
                    'client_sub_role' => $role === UserRole::Client ? ($data['client_sub_role'] ?? null) : null,
                    'must_change_password' => false,
                ])->save();

                $this->syncAssignedClients($user, $clientIds, $actor);

                return $user;
            }

            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                // La password non la sceglie chi crea l'utente: ne mette una
                // casuale che nessuno conosce, e l'utente sceglie la sua dal
                // link che riceve subito dopo.
                'password' => Hash::make(Str::random(64)),
                'role' => $role,
                'tenant_id' => $this->tenantFor($actor, $clientId),
                'client_id' => $clientId,
                'client_sub_role' => $role === UserRole::Client ? ($data['client_sub_role'] ?? null) : null,
                'must_change_password' => false,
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

        // Con l'hub l'invito con il link per la password l'ha già mandato lui.
        if (! $this->viaHub()) {
            $this->sendPasswordLink($user, $actor, welcome: true);
        }

        return $user;
    }

    /**
     * Manda all'utente il link per scegliere la password.
     *
     * È l'unico modo in cui lo studio interviene su una password: la sceglie
     * l'utente, mai l'amministratore. Vale per l'utente appena creato
     * (`$welcome`) e per chi l'ha dimenticata. Il link dura 72 ore e sta in
     * una tabella sua (broker `account_setup`), separata dai link chiesti da
     * soli dalla pagina di accesso, che durano un'ora.
     */
    public function sendPasswordLink(User $user, User $actor, bool $welcome = false): void
    {
        if ($this->viaHub()) {
            throw ValidationException::withMessages([
                'email' => 'La password si rimette su FIANCA: '.HubClient::pagina('password/dimenticata'),
            ]);
        }

        $token = Password::broker('account_setup')->createToken($user);

        $url = route('password.reset', [
            'token' => $token,
            'email' => $user->email,
            'attivazione' => 1,
        ]);

        Mail::to($user->email)->send(new AccountSetupMail(
            user: $user,
            url: $url,
            welcome: $welcome,
            sentByName: (string) $actor->name,
        ));

        $this->audit->log(
            action: AuditAction::PasswordLinkSent,
            subject: $user,
            meta: ['welcome' => $welcome],
            actor: $actor,
        );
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

        // Il ruolo è di Growth ma l'hub lo conserva sull'abilitazione, e al
        // login vale quello: cambiarlo solo qui durerebbe fino al prossimo
        // accesso.
        $nuovoRuolo = $data['role'] instanceof UserRole ? $data['role'] : UserRole::from((string) $data['role']);
        if ($this->viaHub() && $user->hub_utente_id !== null && $nuovoRuolo !== $previousRole) {
            $this->hubPersone->abilita((int) $user->hub_utente_id, $nuovoRuolo->value);
        }

        $user = DB::transaction(function () use ($user, $data, $actor, $clientIds): User {
            $role = $data['role'] instanceof UserRole
                ? $data['role']
                : UserRole::from((string) $data['role']);

            $clientId = $role === UserRole::Client ? ($data['client_id'] ?? null) : null;

            $attributes = [
                'name' => $data['name'],
                'email' => $data['email'],
                'role' => $role,
                'tenant_id' => $this->tenantFor($actor, $clientId, $user->tenant_id),
                'client_id' => $clientId,
                'client_sub_role' => $role === UserRole::Client ? ($data['client_sub_role'] ?? null) : null,
            ];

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

            $tenantId = $this->tenantForInvitation($invitation);

            if ($user === null) {
                $user = User::create([
                    'name' => Str::before($invitation->email, '@'),
                    'email' => $invitation->email,
                    'password' => Hash::make($password),
                    'role' => $invitation->role,
                    'tenant_id' => $tenantId,
                    'client_id' => $invitation->client_id,
                    'client_sub_role' => $invitation->client_sub_role,
                    'must_change_password' => false,
                ]);
            } else {
                $user->update([
                    'password' => Hash::make($password),
                    'role' => $invitation->role,
                    'tenant_id' => $tenantId,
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
     * In quale studio nasce questo utente.
     *
     * Tre casi, in ordine:
     *
     * 1. **utente cliente** → lo studio della sua azienda. È l'invariante che
     *    tiene in piedi l'Area Cliente: se differissero, il cliente entrerebbe
     *    in un perimetro dove la sua azienda non esiste e vedrebbe una pagina
     *    vuota senza capire perché;
     * 2. **utente dello staff** → lo studio di chi lo sta creando. Un admin
     *    crea colleghi nel proprio studio, non altrove;
     * 3. quello che l'utente aveva già (in modifica), o il default.
     *
     * Il superadmin fa eccezione al punto 2 soltanto perché il suo studio è
     * comunque un vero studio: creando un collega gli dà il proprio, ed è
     * quello che serve per creare altri superadmin.
     */
    private function tenantFor(User $actor, int|string|null $clientId, ?string $corrente = null): string
    {
        if (filled($clientId)) {
            $tenantAzienda = Client::withoutTenancy()->whereKey($clientId)->value('tenant_id');

            if (filled($tenantAzienda)) {
                return (string) $tenantAzienda;
            }
        }

        if (filled($actor->tenant_id)) {
            return (string) $actor->tenant_id;
        }

        return $corrente ?? (string) config('fianca.default_tenant', 'default');
    }

    /**
     * Lo studio di un invito: dall'azienda se è un cliente, altrimenti da chi
     * ha invitato.
     *
     * Non c'è una colonna `tenant_id` su `user_invitations` perché
     * `invited_by` la rende superflua, e una colonna in più sarebbe un secondo
     * posto da tenere allineato.
     */
    private function tenantForInvitation(UserInvitation $invitation): string
    {
        if (filled($invitation->client_id)) {
            $tenantAzienda = Client::withoutTenancy()
                ->whereKey($invitation->client_id)
                ->value('tenant_id');

            if (filled($tenantAzienda)) {
                return (string) $tenantAzienda;
            }
        }

        $tenantInvitante = User::query()
            ->whereKey($invitation->invited_by)
            ->value('tenant_id');

        return filled($tenantInvitante)
            ? (string) $tenantInvitante
            : (string) config('fianca.default_tenant', 'default');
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
