<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\ClientSubRole;
use App\Enums\UserRole;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $tenant_id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string|null $password Null con l'identità dall'hub FIANCA.
 * @property int|null $hub_utente_id
 * @property Carbon|null $sessioni_valide_da
 * @property UserRole|null $role
 * @property int|null $client_id
 * @property ClientSubRole|null $client_sub_role
 * @property bool $must_change_password
 * @property bool $can_validate_grants
 * @property bool $email_digest_enabled
 * @property bool $grant_notices_enabled
 * @property string|null $two_factor_secret
 * @property array<int, string>|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property int|null $two_factor_last_window
 * @property array<string, mixed>|null $dashboard_filters_preset
 * @property array<string, mixed>|null $actions_board_filters_preset
 * @property array<string, mixed>|null $grant_filters_preset
 * @property string|null $google_workspace_id
 * @property string|null $google_workspace_email
 * @property array<string, mixed>|null $google_workspace_token
 * @property Carbon|null $google_workspace_connected_at
 */
#[Fillable([
    'name',
    'email',
    'tenant_id',
    'password',
    'role',
    'client_id',
    'client_sub_role',
    'must_change_password',
    'email_digest_enabled',
    'grant_notices_enabled',
    'dashboard_filters_preset',
    'actions_board_filters_preset',
    'grant_filters_preset',
    'google_workspace_id',
    'google_workspace_email',
    'google_workspace_token',
    'google_workspace_connected_at',
])]
/*
 * Il segreto TOTP e i codici di recupero non escono mai dal modello
 * serializzato, come la password: un payload Inertia che li contenesse
 * vanificherebbe l'intera misura.
 *
 * Non sono nemmeno `Fillable`: si scrivono solo da TwoFactorService con
 * forceFill, perche' un `update()` di massa da un form non deve poterli
 * toccare.
 */
#[Hidden([
    'password',
    'remember_token',
    'google_workspace_token',
    'two_factor_secret',
    'two_factor_recovery_codes',
])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use BelongsToTenant, HasFactory, Notifiable;

    /**
     * Valori di partenza sulle istanze nuove.
     *
     * Rispecchia il default della colonna. Senza, un utente appena creato ha
     * l'attributo a null in memoria finche' qualcuno non ricarica il modello:
     * il comando del riepilogo leggerebbe null, lo tratterebbe come «spento»
     * e il cliente non riceverebbe mai la prima email.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'email_digest_enabled' => true,
        'grant_notices_enabled' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'can_use_client_signatures' => 'boolean',
            'can_validate_grants' => 'boolean',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'client_sub_role' => ClientSubRole::class,
            'must_change_password' => 'boolean',
            'sessioni_valide_da' => 'datetime',
            'email_digest_enabled' => 'boolean',
            'grant_notices_enabled' => 'boolean',

            /*
             * Il segreto TOTP e i codici di recupero sono cifrati con la
             * APP_KEY: un dump del database rubato senza il file .env non
             * basta a produrre codici validi.
             *
             * Conseguenza da ricordare: ruotare la APP_KEY li rende
             * illeggibili e costringe tutti a riconfigurare il 2FA.
             */
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'dashboard_filters_preset' => 'array',
            'actions_board_filters_preset' => 'array',
            'grant_filters_preset' => 'array',
            'google_workspace_token' => 'encrypted:array',
            'google_workspace_connected_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Le aziende che un utente cliente può aprire.
     *
     * `client_id` è quella attiva adesso, ed è sempre una di queste.
     *
     * @return BelongsToMany<Client, $this>
     */
    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Client::class, 'client_user_companies')
            ->withTimestamps()
            ->orderBy('company_name');
    }

    /** @return array<int, int> */
    public function companyIds(): array
    {
        return $this->companies()->pluck('clients.id')->map(fn ($id): int => (int) $id)->all();
    }

    public function switchToCompany(int $clientId): void
    {
        $this->forceFill(['client_id' => $clientId])->save();
        $this->unsetRelation('client');
    }

    protected static function booted(): void
    {
        // L'azienda attiva sta sempre nell'elenco, da qualunque strada arrivi
        // (modulo utenti, invito accettato).
        static::saved(function (User $user): void {
            if ($user->isClientUser() && $user->client_id !== null
                && ($user->wasRecentlyCreated || $user->wasChanged(['client_id', 'role']))) {
                $user->companies()->syncWithoutDetaching([$user->client_id]);
            }
        });
    }

    /**
     * Lo studio a cui l'utente appartiene.
     *
     * Colonna su `users` e non dedotta dall'azienda collegata: lo staff non ha
     * un'azienda, e dedurla da là faceva risultare ogni operatore di ogni
     * studio sul tenant `default`.
     *
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Clienti assegnati a editor e viewer. Irrilevante per admin (vede tutto)
     * e per gli utenti cliente (legati alla propria azienda da client_id).
     */
    /** @return BelongsToMany<Client, $this> */
    public function assignedClients(): BelongsToMany
    {
        return $this->belongsToMany(Client::class, 'client_user_assignments')
            ->withTimestamps();
    }

    /** @return HasMany<ClientUserAssignment, $this> */
    public function clientAssignments(): HasMany
    {
        return $this->hasMany(ClientUserAssignment::class);
    }

    /**
     * Il canale Telegram, se collegato.
     *
     * Uno solo: piu' chat per lo stesso utente moltiplicherebbero i punti da
     * revocare quando serve chiudere in fretta.
     *
     * @return HasOne<TelegramLink, $this>
     */
    public function telegramLink(): HasOne
    {
        return $this->hasOne(TelegramLink::class);
    }

    /** @return HasMany<Client, $this> */
    public function createdClients(): HasMany
    {
        return $this->hasMany(Client::class, 'created_by');
    }

    /** @return HasMany<Client, $this> */
    public function updatedClients(): HasMany
    {
        return $this->hasMany(Client::class, 'updated_by');
    }

    /** @return HasMany<Project, $this> */
    public function createdProjects(): HasMany
    {
        return $this->hasMany(Project::class, 'created_by');
    }

    /** @return HasMany<Project, $this> */
    public function updatedProjects(): HasMany
    {
        return $this->hasMany(Project::class, 'updated_by');
    }

    /**
     * Amministratore di studio. NON comprende il superadmin: per «può tutto»
     * si usa `canAdminister()`.
     */
    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    public function isSuperadmin(): bool
    {
        return $this->role === UserRole::Superadmin;
    }

    public function isSupervisor(): bool
    {
        return $this->role === UserRole::Supervisor;
    }

    /**
     * Gestisce utenti, ruoli e configurazioni: superadmin o admin di studio.
     *
     * È questo, non `isAdmin()`, il controllo da usare per «accesso pieno»:
     * `isAdmin()` è la verifica di un ruolo preciso, e usarla per intendere
     * «può tutto» avrebbe chiuso fuori il superadmin dalle pagine di
     * amministrazione — con un 403 inspiegabile proprio per il ruolo che
     * dovrebbe poter fare di più.
     */
    public function canAdminister(): bool
    {
        return $this->role?->canAdminister() ?? false;
    }

    public function isEditor(): bool
    {
        return $this->role === UserRole::Editor;
    }

    public function isViewer(): bool
    {
        return $this->role === UserRole::Viewer;
    }

    public function isClientUser(): bool
    {
        return $this->role === UserRole::Client;
    }

    /**
     * Cliente «locale»: vive dentro Growth, non nell'hub FIANCA.
     *
     * È l'unico confine su cui si regge la porta locale quando l'hub è acceso
     * (invito, accesso, cambio password), e per questo serve TUTTE e tre le
     * condizioni insieme, non la sola assenza di `hub_utente_id`:
     *
     * - `role === Client`: lo staff non entra mai da questa porta. È QUESTA la
     *   condizione che tiene fuori l'accesso d'emergenza (l'utente id 1, un
     *   superadmin locale con `hub_utente_id` nullo e una password locale): lo
     *   esclude il ruolo, non la password, che l'id 1 ce l'ha;
     * - `hub_utente_id === null`: chi arriva dall'hub passa dall'hub;
     * - `password !== null`: dev'esserci una credenziale locale con cui
     *   accedere. Esclude una riga `client` senza password locale (per esempio
     *   una in corso d'aggancio all'hub), che non ha una porta locale da aprire.
     *
     * Rivalutato a ogni richiesta: appena un cliente locale viene agganciato
     * all'hub (`hub_utente_id` valorizzato) smette di esserlo.
     */
    public function isLocalClient(): bool
    {
        return $this->role === UserRole::Client
            && $this->hub_utente_id === null
            && $this->password !== null;
    }

    /**
     * La pagina da cui l'utente parte dopo l'accesso.
     *
     * Fino al 29/11/2026 tutti finivano su /dashboard, che è dello staff: un
     * cliente che entrava dalla pagina di accesso normale (e non dal link
     * dell'invito) si trovava davanti un 403 invece della sua area.
     */
    public function homeUrl(): string
    {
        return $this->isClientUser()
            ? route('client-area.index', absolute: false)
            : route('dashboard', absolute: false);
    }

    /**
     * Utente interno allo studio (admin, editor, viewer).
     */
    public function isStaff(): bool
    {
        return $this->role?->isStaff() ?? false;
    }

    /**
     * Un utente senza ruolo non accede a nulla: resta in attesa di abilitazione.
     */
    public function hasRole(): bool
    {
        return $this->role !== null;
    }

    public function canWrite(): bool
    {
        return $this->role?->canWrite() ?? false;
    }

    /**
     * Il permesso «Valida bandi». Lo dà un amministratore, persona per
     * persona: il ruolo da solo non basta, nemmeno il suo.
     */
    public function canValidateGrants(): bool
    {
        return (bool) $this->can_validate_grants && $this->canWrite();
    }

    /**
     * ID dei clienti su cui l'utente ha visibilità.
     *
     * Ritorna null per chi non ha limiti: superadmin, admin di studio e
     * **supervisore**. Il supervisore verifica il lavoro degli operatori, e un
     * controllo che vede solo i clienti che gli sono stati assegnati non è un
     * controllo: non saprebbe di quello che non gli è stato dato.
     *
     * @return array<int, int>|null
     */
    public function visibleClientIds(): ?array
    {
        if ($this->role?->seesFullPortfolio()) {
            return null;
        }

        if ($this->role?->isScopedToAssignments()) {
            return $this->assignedClients()->pluck('clients.id')->all();
        }

        if ($this->isClientUser() && $this->client_id !== null) {
            return [(int) $this->client_id];
        }

        return [];
    }

    /**
     * Il secondo fattore e' attivo e confermato.
     *
     * Confermato e' la parte che conta: un segreto generato e mai verificato
     * non protegge niente e chiuderebbe fuori chi ha abbandonato la
     * configurazione a metà.
     */
    public function hasTwoFactorEnabled(): bool
    {
        /*
         * Si guarda SOLO la conferma, non il segreto.
         *
         * Leggere il segreto qui vorrebbe dire decifrarlo a ogni richiesta, e
         * dopo una rotazione della APP_KEY la decifratura solleva: un 500 su
         * ogni pagina invece di un «codice non valido» sulla schermata di
         * verifica.
         *
         * L'invariante «conferma e segreto esistono insieme» la mantiene
         * TwoFactorService, che e' l'unico punto di scrittura: `disable()`
         * azzera entrambi.
         */
        return $this->two_factor_confirmed_at !== null;
    }

    /**
     * Il secondo fattore e' obbligatorio per il suo ruolo.
     */
    public function mustUseTwoFactor(): bool
    {
        return (bool) $this->role?->requiresTwoFactor();
    }

    /**
     * Deve ancora configurarlo, ed e' obbligatorio.
     */
    public function needsTwoFactorEnrollment(): bool
    {
        return $this->mustUseTwoFactor() && ! $this->hasTwoFactorEnabled();
    }
}
