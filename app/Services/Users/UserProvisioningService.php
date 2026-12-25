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
use App\Services\Grants\Validation\GrantValidationService;
use App\Services\Hub\HubClient;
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
    public function __construct(private AuditLogger $audit) {}

    /**
     * Con l'identità dall'hub le persone le crea il cruscotto FIANCA (come in
     * Contract): qui non si crea nessuno e la password non esiste.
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
        $user = DB::transaction(function () use ($data, $actor, $clientIds): User {
            $role = $data['role'] instanceof UserRole
                ? $data['role']
                : UserRole::from((string) $data['role']);

            $companyIds = $this->companyIds($data, $role);
            $clientId = $companyIds[0] ?? null;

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

            $user->companies()->sync($companyIds);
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

        $this->sendPasswordLink($user, $actor, welcome: true);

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
        $previousCompanies = $user->companyIds();

        $user = DB::transaction(function () use ($user, $data, $actor, $clientIds): User {
            $role = $data['role'] instanceof UserRole
                ? $data['role']
                : UserRole::from((string) $data['role']);

            // Un cliente locale non diventa staff da qui: il suo ruolo resta
            // client finché non è agganciato all'hub. Promuoverlo darebbe
            // l'accesso dello staff a un'utenza con password locale, fuori
            // dall'hub.
            if ($this->viaHub() && $user->isLocalClient() && $role !== UserRole::Client) {
                throw ValidationException::withMessages([
                    'role' => 'Un cliente locale non può diventare staff: lo staff si gestisce dal cruscotto FIANCA.',
                ]);
            }

            if (! $role->canWrite()) {
                app(GrantValidationService::class)->assertNotLastValidator($user, 'role');

                // Il permesso non resta in sospeso: se torna operatore si ridà.
                $user->can_validate_grants = false;
            }

            $companyIds = $this->companyIds($data, $role);

            // Chi sta lavorando su un'azienda che gli resta non se la vede
            // cambiare sotto le mani.
            $clientId = in_array((int) $user->client_id, $companyIds, true)
                ? (int) $user->client_id
                : ($companyIds[0] ?? null);

            $attributes = [
                'name' => $data['name'],
                'email' => $data['email'],
                'role' => $role,
                'tenant_id' => $this->tenantFor($actor, $clientId, $user->tenant_id),
                'client_id' => $clientId,
                'client_sub_role' => $role === UserRole::Client ? ($data['client_sub_role'] ?? null) : null,
            ];

            $user->update($attributes);
            $user->companies()->sync($companyIds);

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

        // Dare a qualcuno i dati di un'altra azienda lascia traccia.
        $companies = $user->companyIds();
        if (array_diff($companies, $previousCompanies) || array_diff($previousCompanies, $companies)) {
            $this->audit->log(
                action: AuditAction::UserClientsAssigned,
                subject: $user,
                meta: ['client_ids' => $companies],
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
     * Le aziende di un utente cliente; nessuna per lo staff.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, int>
     */
    private function companyIds(array $data, UserRole $role): array
    {
        if ($role !== UserRole::Client) {
            return [];
        }

        $ids = ($data['client_ids'] ?? []) ?: array_filter([$data['client_id'] ?? null]);

        return array_values(array_unique(array_map('intval', $ids)));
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
        // Con l'accesso dall'hub da Growth si invitano solo i clienti finali;
        // lo staff vive sull'hub. Ridondante con il controller, di proposito:
        // è l'unico punto di creazione, e un invito staff non deve poter nascere
        // da nessuna strada.
        if ($this->viaHub() && $role !== UserRole::Client) {
            throw ValidationException::withMessages([
                'role' => 'Con l\'accesso FIANCA lo staff si crea sul cruscotto FIANCA: da Growth si invitano i clienti.',
            ]);
        }

        // Mai sovrascrivere con un invito locale un'identità dell'hub o un
        // utente dello staff già attivo.
        $esistente = User::withoutGlobalScopes()->where('email', $email)->first();
        if ($esistente !== null && ($esistente->hub_utente_id !== null
            || ($esistente->hasRole() && ! $esistente->isClientUser()))) {
            throw ValidationException::withMessages([
                'email' => 'Questa email è già una persona FIANCA o dello staff: si gestisce dal cruscotto FIANCA.',
            ]);
        }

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

        // Con l'hub acceso un invito può valere solo per un cliente: lo staff
        // non entra da questa porta.
        abort_if(
            $this->viaHub() && $invitation->role !== UserRole::Client,
            403,
            'Questo invito non è valido con l\'accesso FIANCA.'
        );

        // Mai sovrascrivere password e ruolo di un'identità dell'hub o di un
        // utente dello staff: l'invito vale solo per creare o riattivare un
        // cliente locale.
        $esistente = User::withoutGlobalScopes()->where('email', $invitation->email)->first();
        abort_if(
            $esistente !== null && ($esistente->hub_utente_id !== null
                || ($esistente->hasRole() && ! $esistente->isClientUser())),
            403,
            'Questa email è già una persona FIANCA: l\'invito non può sovrascriverla.'
        );

        $user = DB::transaction(function () use ($invitation, $password): User {
            // Senza lo scope di studio: l'accettazione è una richiesta guest
            // (nessun tenant in contesto), e con lo scope la riga esistente non
            // si troverebbe — si creerebbe un duplicato della stessa email
            // invece di riattivarla. Lo studio giusto lo dà l'invito
            // (`tenantForInvitation`), e il controllo `$esistente` qui sopra
            // tiene già fuori le identità hub e lo staff.
            $user = User::withoutGlobalScopes()->where('email', $invitation->email)->first();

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
            } elseif ($this->viaHub() && $user->isLocalClient()) {
                // Recupero password di un cliente locale già attivo: si
                // reimposta SOLO la password e si chiudono le sessioni aperte
                // (`sessioni_valide_da`). Azienda, collegamenti (FBA/DBR),
                // ruolo e studio restano: un re-invito per la password non deve
                // riprovvigionare l'utenza né fargli perdere le aziende seguite.
                // `sessioni_valide_da` è guarded: forceFill, come altrove.
                $user->forceFill([
                    'password' => Hash::make($password),
                    'must_change_password' => false,
                    'sessioni_valide_da' => now(),
                ])->save();
            } else {
                // Riga esistente che si (ri)attiva: le sessioni aperte prima
                // cadono (`sessioni_valide_da`, guarded → forceFill), così un
                // vecchio accesso non sopravvive al cambio.
                $user->forceFill([
                    'password' => Hash::make($password),
                    'role' => $invitation->role,
                    'tenant_id' => $tenantId,
                    'client_id' => $invitation->client_id,
                    'client_sub_role' => $invitation->client_sub_role,
                    'must_change_password' => false,
                    'sessioni_valide_da' => now(),
                ])->save();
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

    /**
     * Dà a un utente l'accesso a un cliente, se il suo ruolo lo richiede.
     *
     * Un editor (o un viewer) vede solo i clienti elencati in
     * client_user_assignments: senza questa riga, assegnargli una lavorazione
     * o una pratica non gli farebbe vedere né il cliente né le pratiche, i
     * progetti e i documenti che ne dipendono — il difetto per cui
     * un'operatrice appena assegnata «non vede niente».
     *
     * I ruoli che vedono tutto il portafoglio (admin, supervisore) non ne
     * hanno bisogno, e non si attraversano mai gli studi: un'assegnazione
     * verso un utente di un altro tenant non si crea.
     *
     * Ritorna true se l'accesso è stato creato adesso (non c'era già): serve
     * a chi assegna per sapere se ha appena allargato la visibilità.
     */
    public function grantClientAccess(User $user, Client $client, User $actor): bool
    {
        if (! $user->role?->isScopedToAssignments()) {
            return false;
        }

        // Mai fra studi diversi.
        if ($user->tenant_id !== $client->tenant_id) {
            return false;
        }

        $assignment = ClientUserAssignment::query()->firstOrCreate([
            'user_id' => $user->id,
            'client_id' => $client->id,
        ], [
            'assigned_by' => $actor->id,
        ]);

        // L'audit solo quando l'accesso è nuovo: un firstOrCreate che non
        // crea niente non è un'azione da registrare.
        if ($assignment->wasRecentlyCreated) {
            $this->audit->log(
                action: AuditAction::UserClientsAssigned,
                subject: $user,
                meta: [
                    'client_ids' => [$client->id],
                    'reason' => 'assegnazione del lavoro',
                ],
                actor: $actor,
            );
        }

        return $assignment->wasRecentlyCreated;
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
