<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Enums\ClientSubRole;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\Alerts\AlertEngine;
use App\Services\Audit\AuditLogger;
use App\Services\Grants\Validation\GrantValidationService;
use App\Services\Hub\HubClient;
use App\Services\Telegram\TelegramLinkService;
use App\Services\Users\TwoFactorService;
use App\Services\Users\UserProvisioningService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', User::class);

        $users = User::query()
            ->with([
                'client:id,company_name',
                'tenant:id,name',
                'assignedClients:id,company_name',
                'companies:id,company_name',
                'telegramLink:id,user_id,chat_username,confirmed_until',
            ])
            ->latest('id')
            ->paginate(15)
            ->through(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role?->value,
                'role_label' => $user->role?->label() ?? 'Non abilitato',

                // Il superadmin creato qui prima dell'hub: con l'hub acceso non
                // entra, ma e' la via per rientrare se un giorno si scollega.
                'emergency_access' => (bool) config('fianca.hub.accesso')
                    && $user->hub_utente_id === null
                    && $user->isSuperadmin(),

                // Cliente locale: vive solo dentro Growth, quindi da qui si può
                // anche eliminare (lo staff no: si gestisce sul cruscotto).
                'local_client' => $user->isLocalClient(),

                /*
                 * Che perimetro ha questo utente, deciso dal server.
                 *
                 * Prima la colonna lo deduceva in Vue confrontando il ruolo
                 * con `'admin'` e `['editor','viewer']`: aggiunto il
                 * supervisore, che vede tutto il portafoglio, la riga avrebbe
                 * mostrato un trattino — cioè «nessun cliente» proprio per il
                 * ruolo che li vede tutti.
                 */
                'tenant' => [
                    'id' => $user->tenant_id,
                    // `->` e non `?->`: con `??` a destra il nullsafe e' superfluo, e il
                    // fallback serve perche' la chiave esterna esiste solo su MariaDB.
                    'name' => $user->tenant->name ?? $user->tenant_id,
                ],
                'sees_all_clients' => $user->role?->seesFullPortfolio() ?? false,
                'needs_assignments' => $user->role?->isScopedToAssignments() ?? false,
                'must_change_password' => (bool) $user->must_change_password,

                /*
                 * Stato del secondo fattore.
                 *
                 * `two_factor_pending` e' il dato che serve davvero: dice chi
                 * DEVE averlo e non l'ha ancora configurato. Senza questa
                 * colonna in elenco, accorgersene richiederebbe di chiedere a
                 * ognuno.
                 */
                'two_factor_enabled' => $user->hasTwoFactorEnabled(),
                'two_factor_required' => $user->mustUseTwoFactor(),
                'two_factor_pending' => $user->needsTwoFactorEnrollment(),

                /*
                 * Canale Telegram.
                 *
                 * In elenco perche' e' un accesso aggiuntivo su un servizio
                 * esterno: senza questa colonna, sapere chi ne ha uno
                 * richiederebbe di chiederlo a ognuno - e dopo un telefono
                 * perso si deve poter guardare, non chiedere.
                 */
                'telegram' => $user->telegramLink === null ? null : [
                    'chat' => $user->telegramLink->chat_username,
                    'active' => $user->telegramLink->isActive(),
                    'confirmed_until' => $user->telegramLink->confirmed_until?->toDateString(),
                ],
                'client' => $user->client ? [
                    'id' => $user->client->id,
                    'company_name' => $user->client->company_name,
                ] : null,
                'companies' => $user->companies->pluck('company_name')->all(),
                'assigned_clients' => $user->assignedClients
                    ->map(fn (Client $client): array => [
                        'id' => $client->id,
                        'company_name' => $client->company_name,
                    ])
                    ->values()
                    ->all(),
            ]);

        return Inertia::render('Users/Index', [
            'users' => $users,

            /*
             * La colonna «Studio» compare solo al superadmin.
             *
             * Per tutti gli altri l'elenco contiene un solo studio - il loro -
             * e una colonna con sempre lo stesso valore e' rumore.
             */
            'showTenant' => (bool) $request->user()?->isSuperadmin(),
            'invitations' => $this->invitationRows(),
            'roles' => $this->roleOptions(),
            'clients' => $this->clientOptions(),
        ]);
    }

    /**
     * Con l'identità dall'hub le persone si creano sul cruscotto FIANCA, come
     * in Contract: Growth non crea utenze e non manda inviti. Chi entra per
     * la prima volta compare qui da solo, e lo studio gli assegna ruolo e
     * azienda.
     */
    private function personeSuFianca(): RedirectResponse
    {
        return redirect()->route('users.index')->with(
            'error',
            'Le persone si aggiungono e si tolgono sul cruscotto FIANCA ('.HubClient::pagina('cruscotto/persone').'). '
                .'Al primo accesso compaiono qui, e da qui assegni ruolo e azienda.'
        );
    }

    public function create(Request $request): Response|RedirectResponse
    {
        $this->authorize('create', User::class);

        if (config('fianca.hub.accesso')) {
            return $this->personeSuFianca();
        }

        return Inertia::render('Users/Form', [
            'mode' => 'create',
            'user' => null,
            'clients' => $this->clientOptions(),
            'roles' => $this->roleOptions(),
            'subRoles' => $this->subRoleOptions(),
        ]);
    }

    public function store(Request $request, UserProvisioningService $provisioning)
    {
        $this->authorize('create', User::class);

        if (config('fianca.hub.accesso')) {
            return $this->personeSuFianca();
        }

        $validated = $this->validateUser($request);

        $provisioning->createUser(
            data: $validated,
            actor: $request->user(),
            clientIds: $validated['assigned_client_ids'] ?? [],
        );

        return redirect()->route('users.index')->with(
            'success',
            'Utente creato. Gli abbiamo mandato per email il link per scegliere la password.'
        );
    }

    public function show(string $id)
    {
        abort(404);
    }

    public function edit(Request $request, User $user): Response
    {
        $this->authorize('update', $user);

        return Inertia::render('Users/Form', [
            'mode' => 'edit',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role?->value,
                'client_ids' => $user->companyIds(),
                'client_sub_role' => $user->client_sub_role?->value,
                'assigned_client_ids' => $user->assignedClients()->pluck('clients.id')->all(),
                'can_use_client_signatures' => (bool) $user->can_use_client_signatures,
                'can_validate_grants' => (bool) $user->can_validate_grants,
                'can_write' => $user->canWrite(),
                // Un cliente locale non è sull'hub: la scheda non deve
                // rimandarlo al cruscotto FIANCA per nome, email e password.
                'local_client' => $user->isLocalClient(),
            ],
            'clients' => $this->clientOptions(),
            'roles' => $this->roleOptions(),
            'subRoles' => $this->subRoleOptions(),
        ]);
    }

    public function update(Request $request, User $user, UserProvisioningService $provisioning)
    {
        $this->authorize('update', $user);

        $validated = $this->validateUser($request, $user);

        $provisioning->updateUser(
            user: $user,
            data: $validated,
            actor: $request->user(),
            clientIds: $validated['assigned_client_ids'] ?? [],
        );

        return redirect()->route('users.index')->with('success', 'Utente aggiornato con successo.');
    }

    /**
     * Manda all'utente il link per scegliere una nuova password.
     *
     * Lo studio non imposta mai la password di qualcun altro: al massimo
     * manda il link, e la password la sceglie chi la usa.
     */
    public function sendPasswordLink(Request $request, User $user, UserProvisioningService $provisioning)
    {
        $this->authorize('update', $user);

        $provisioning->sendPasswordLink($user, $request->user());

        return back()->with('success', 'Link per scegliere la password mandato a '.$user->email.'.');
    }

    public function destroy(Request $request, User $user, AuditLogger $audit)
    {
        $this->authorize('delete', $user);

        if ((int) $request->user()->id === (int) $user->id) {
            return back()->with('error', 'Non puoi eliminare il tuo utente.');
        }

        // Con l'hub chi entra lo decide FIANCA: eliminare la riga dello staff
        // qui non toglierebbe l'accesso, la persona ricomparirebbe al login
        // dopo. Il cliente locale invece vive solo qui: lo studio deve poterlo
        // togliere da Growth.
        if (config('fianca.hub.accesso') && ! $user->isLocalClient()) {
            return $this->personeSuFianca();
        }

        try {
            app(GrantValidationService::class)->assertNotLastValidator($user, 'user');
        } catch (ValidationException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        // Registrato prima dell'eliminazione: dopo, email e ruolo sarebbero persi.
        $audit->log(
            action: AuditAction::UserDeleted,
            subject: $user,
            meta: [
                'email' => $user->email,
                'role' => $user->role?->value,
                'local_client' => $user->isLocalClient(),
            ],
            actor: $request->user(),
        );

        // Un utente eliminato non deve poter rientrare da un invito ancora
        // pendente: si revocano quelli per la sua email.
        UserInvitation::query()
            ->pending()
            ->where('email', $user->email)
            ->update(['revoked_at' => now()]);

        $user->delete();

        return redirect()->route('users.index')->with('success', 'Utente eliminato con successo.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateUser(Request $request, ?User $user = null): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user?->id),
            ],
            /*
             * I ruoli assegnabili dipendono da CHI assegna.
             *
             * Un amministratore di studio non può creare un superadmin: è il
             * ruolo che vede tutti gli studi, e se bastasse una tendina a
             * darselo l'isolamento fra studi sarebbe una cortesia. Il
             * controllo sta nella convalida e non solo nella tendina, perché
             * la tendina si aggira con una richiesta a mano.
             */
            'role' => [
                'required',
                Rule::in(UserRole::assignableValuesFor($request->user()?->role)),
            ],
            // `client_ids` le aziende di un utente cliente; `client_id` e' la
            // forma con una sola azienda.
            'client_id' => ['nullable', 'integer'],
            'client_ids' => ['array'],
            'client_ids.*' => ['integer'],
            'client_sub_role' => ['nullable', Rule::in(array_column(ClientSubRole::cases(), 'value'))],
            'assigned_client_ids' => ['array'],
            'assigned_client_ids.*' => ['integer', 'exists:clients,id'],
        ];

        $validated = $request->validate($rules, [], [
            'assigned_client_ids' => 'clienti assegnati',
        ]);

        $role = UserRole::from($validated['role']);

        // Un utente cliente deve essere legato a un'azienda, altrimenti
        // l'Area Cliente non avrebbe niente da mostrare.
        if ($role === UserRole::Client) {
            $validated['client_ids'] = $this->companiesOf($validated);
        }

        // Le assegnazioni valgono solo per editor e viewer.
        if (! $role->isScopedToAssignments()) {
            $validated['assigned_client_ids'] = [];
        }

        return $validated;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function invitationRows(): array
    {
        return UserInvitation::query()
            ->with('client:id,company_name')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (UserInvitation $invitation): array => [
                'id' => $invitation->id,
                'email' => $invitation->email,
                'role_label' => $invitation->role->label(),
                'company_name' => $invitation->client?->company_name,
                'status' => $invitation->status(),
                'expires_at' => $invitation->expires_at->format('d/m/Y H:i'),
                'can_resend' => ! $invitation->isAccepted(),
            ])
            ->values()
            ->all();
    }

    /**
     * Etichette dei ruoli: unica fonte è l'enum UserRole.
     *
     * L'elenco dipende da chi sta guardando: a un amministratore di studio il
     * superadmin non compare nemmeno. La convalida lo rifiuta comunque — qui
     * si evita solo di mostrare una scelta che verrebbe respinta.
     *
     * @return array<int, array<string, bool|string>>
     */
    private function roleOptions(): array
    {
        $assegnabili = UserRole::assignableValuesFor(request()->user()?->role);

        $ruoli = array_filter(
            UserRole::cases(),
            fn (UserRole $role): bool => in_array($role->value, $assegnabili, true)
        );

        return array_values(array_map(fn (UserRole $role): array => [
            'value' => $role->value,
            'label' => $role->label(),
            'description' => $role->description(),

            // Chi ha una lista di clienti assegnati lo dice l'enum, non una
            // lista di ruoli ricopiata nel componente Vue: ricopiata, si
            // dimentica di aggiornarla e il campo sparisce per un ruolo che
            // ne ha bisogno.
            'needs_assignments' => $role->isScopedToAssignments(),
        ], $ruoli));
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function subRoleOptions(): array
    {
        return array_map(fn (ClientSubRole $subRole): array => [
            'value' => $subRole->value,
            'label' => $subRole->label(),
        ], ClientSubRole::cases());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function clientOptions(): array
    {
        return Client::query()
            ->orderBy('company_name')
            ->get(['id', 'company_name'])
            ->map(fn (Client $client): array => [
                'id' => $client->id,
                'company_name' => $client->company_name,
            ])
            ->values()
            ->all();
    }

    /**
     * Sblocca il secondo fattore di un altro utente.
     *
     * Serve a chi ha perso telefono e codici di recupero. Non si puo' usare
     * su se stessi: un admin che si sblocca da solo avrebbe bisogno di
     * entrare, e per entrare serve il secondo fattore — quel caso lo risolve
     * `php artisan fianca:disable-2fa`, che richiede accesso al server.
     *
     * L'operazione abbassa una difesa, quindi e' registrata come azione
     * sensibile nel registro azioni, con l'indicazione che e' stata fatta da
     * qualcun altro.
     */
    /**
     * Il permesso dedicato all'uso di timbro e firma dei clienti.
     *
     * Non sta nel modulo dell'utente con gli altri campi: è un atto a sé,
     * registrato con chi l'ha dato e quando, e solo a personale interno. Il
     * parere legale vuole un permesso dedicato, non un effetto del ruolo.
     */
    public function toggleSignaturePermission(Request $request, User $user, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('update', $user);

        if (! $user->isStaff()) {
            return back()->with('error', 'Il permesso si dà solo al personale interno dello studio.');
        }

        $nuovo = ! $user->can_use_client_signatures;
        $user->forceFill(['can_use_client_signatures' => $nuovo])->save();

        $audit->log(AuditAction::SignaturePermissionChanged, $user, ['granted' => $nuovo], $request->user());

        return back()->with('success', $nuovo
            ? sprintf('%s ora può applicare timbri e firme dei clienti, con delega e conferma.', $user->name)
            : sprintf('%s non può più applicare timbri e firme dei clienti.', $user->name));
    }

    /**
     * Il permesso «Valida bandi»: un atto a sé, come quello delle firme.
     */
    public function toggleGrantValidation(
        Request $request,
        User $user,
        GrantValidationService $validation,
        AlertEngine $alerts,
        AuditLogger $audit,
    ): RedirectResponse {
        $this->authorize('update', $user);

        $granted = ! $user->can_validate_grants;

        if ($granted && ! $user->canWrite()) {
            return back()->with('error', 'Il permesso si dà a chi lavora nello studio e può modificare i dati.');
        }

        if (! $granted) {
            try {
                $validation->assertNotLastValidator($user, 'user');
            } catch (ValidationException $exception) {
                return back()->with('error', $exception->getMessage());
            }
        }

        $user->forceFill(['can_validate_grants' => $granted])->save();
        $audit->log(AuditAction::GrantValidationPermissionChanged, $user, ['granted' => $granted], $request->user());
        $alerts->syncProgramsToValidate($user->tenant_id);

        return back()->with('success', $granted
            ? sprintf('%s ora può validare i bandi.', $user->name)
            : sprintf('%s non può più validare i bandi.', $user->name));
    }

    public function disableTwoFactor(
        Request $request,
        User $user,
        TwoFactorService $twoFactor,
    ): RedirectResponse {
        $this->authorize('update', $user);

        if ($user->id === $request->user()->id) {
            return back()->with(
                'error',
                'Per il tuo account usa la pagina del secondo fattore, oppure '
                .'`php artisan fianca:disable-2fa` se non riesci ad accedere.'
            );
        }

        $twoFactor->disable($user, $request->user());

        $messaggio = $user->mustUseTwoFactor()
            ? sprintf(
                'Secondo fattore sbloccato per %s. Al prossimo accesso dovra\' riconfigurarlo '
                .'prima di poter lavorare.',
                $user->name
            )
            : sprintf('Secondo fattore sbloccato per %s.', $user->name);

        return back()->with('success', $messaggio);
    }

    /**
     * Revoca il canale Telegram di un utente.
     *
     * Sta accanto allo sblocco del secondo fattore perché è lo stesso gesto:
     * un telefono perso si chiude da qui, e chi lo fa non deve cercare in due
     * posti diversi.
     *
     * Il collegamento si **elimina**: una riga revocata che resta a database è
     * un `chat_id` autorizzato in attesa di un errore di query. Il fatto resta
     * nel registro degli accessi.
     */
    public function revokeTelegram(
        Request $request,
        User $user,
        TelegramLinkService $telegram,
    ): RedirectResponse {
        $this->authorize('update', $user);

        $revocato = $telegram->revoke(
            $user,
            $request->user(),
            'revoca dal pannello Utenti'
        );

        return back()->with(
            $revocato ? 'success' : 'error',
            $revocato
                ? sprintf(
                    'Canale Telegram revocato per %s. Per riaprirlo serve un codice nuovo '
                    .'generato da %s.',
                    $user->name,
                    $user->name
                )
                : sprintf('%s non ha un canale Telegram collegato.', $user->name)
        );
    }

    /**
     * Le aziende di un utente cliente, controllate.
     *
     * Si leggono con il filtro di studio attivo: quella di un altro studio qui
     * non esiste. E devono essere tutte dello stesso studio, anche quando
     * assegna un superadmin che li vede tutti: l'utente appartiene a uno solo.
     *
     * @param  array<string, mixed>  $validated
     * @return array<int, int>
     */
    private function companiesOf(array $validated): array
    {
        $ids = ($validated['client_ids'] ?? []) ?: array_filter([$validated['client_id'] ?? null]);
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === []) {
            throw ValidationException::withMessages([
                'client_id' => 'Per un utente cliente serve indicare l\'azienda.',
            ]);
        }

        $tenants = Client::query()->whereKey($ids)->pluck('tenant_id', 'id');

        if ($tenants->count() !== count($ids) || $tenants->unique()->count() > 1) {
            throw ValidationException::withMessages([
                'client_id' => 'Le aziende scelte non esistono o sono di studi diversi.',
            ]);
        }

        return $ids;
    }
}
