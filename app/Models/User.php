<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\ClientSubRole;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property UserRole|null $role
 * @property int|null $client_id
 * @property ClientSubRole|null $client_sub_role
 * @property bool $must_change_password
 * @property bool $email_digest_enabled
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
    'password',
    'role',
    'client_id',
    'client_sub_role',
    'must_change_password',
    'email_digest_enabled',
    'dashboard_filters_preset',
    'actions_board_filters_preset',
    'grant_filters_preset',
    'google_workspace_id',
    'google_workspace_email',
    'google_workspace_token',
    'google_workspace_connected_at',
])]
#[Hidden(['password', 'remember_token', 'google_workspace_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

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
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'client_sub_role' => ClientSubRole::class,
            'must_change_password' => 'boolean',
            'email_digest_enabled' => 'boolean',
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

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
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
     * ID dei clienti su cui l'utente ha visibilità.
     * Ritorna null per l'admin, che non ha limiti.
     *
     * @return array<int, int>|null
     */
    public function visibleClientIds(): ?array
    {
        if ($this->isAdmin()) {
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
}
