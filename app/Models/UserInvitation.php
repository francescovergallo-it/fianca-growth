<?php

namespace App\Models;

use App\Enums\ClientSubRole;
use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $email
 * @property UserRole $role
 * @property int|null $client_id
 * @property ClientSubRole|null $client_sub_role
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $revoked_at
 * @property int|null $accepted_user_id
 * @property int|null $invited_by
 */
class UserInvitation extends Model
{
    protected $fillable = [
        'email',
        'role',
        'client_id',
        'client_sub_role',
        'token_hash',
        'expires_at',
        'accepted_at',
        'accepted_user_id',
        'invited_by',
        'revoked_at',
    ];

    /**
     * Il token in chiaro non viene mai salvato: vive solo nel link inviato.
     */
    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'role' => UserRole::class,
            'client_sub_role' => ClientSubRole::class,
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<User, $this> */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /** @return BelongsTo<User, $this> */
    public function acceptedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_user_id');
    }

    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now());
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isAccepted(): bool
    {
        return $this->accepted_at !== null;
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * Un invito è utilizzabile una volta sola, entro la scadenza e se non
     * è stato revocato. Il confronto sul token usa hash_equals per non
     * esporre informazioni tramite i tempi di risposta.
     */
    public function isUsableWith(string $plainToken): bool
    {
        if ($this->isAccepted() || $this->isRevoked() || $this->isExpired()) {
            return false;
        }

        return hash_equals($this->token_hash, hash('sha256', $plainToken));
    }

    public function status(): string
    {
        return match (true) {
            $this->isRevoked() => 'revocato',
            $this->isAccepted() => 'accettato',
            $this->isExpired() => 'scaduto',
            default => 'in attesa',
        };
    }
}
