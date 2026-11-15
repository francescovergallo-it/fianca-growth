<?php

namespace App\Models;

use App\Enums\AuditAction;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property AuditAction $action
 * @property int|null $user_id
 * @property string|null $actor_email
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property int|null $client_id
 * @property string|null $ip
 * @property string|null $user_agent
 * @property array<string, mixed>|null $meta
 * @property Carbon|null $created_at
 */
class AuditLog extends Model
{
    /**
     * Una riga di audit non si modifica: non serve updated_at.
     */
    public const UPDATED_AT = null;

    protected $fillable = [
        'action',
        'user_id',
        'actor_email',
        'subject_type',
        'subject_id',
        'client_id',
        'ip',
        'user_agent',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'action' => AuditAction::class,
            'meta' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Le righe di audit non si modificano né si eliminano dall'applicazione.
     */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            return false;
        }

        return parent::save($options);
    }

    #[Scope]
    protected function forAction(Builder $query, ?string $action): void
    {
        if (filled($action)) {
            $query->where('action', $action);
        }
    }

    #[Scope]
    protected function forUser(Builder $query, ?int $userId): void
    {
        if ($userId !== null) {
            $query->where('user_id', $userId);
        }
    }

    #[Scope]
    protected function forClient(Builder $query, ?int $clientId): void
    {
        if ($clientId !== null) {
            $query->where('client_id', $clientId);
        }
    }

    #[Scope]
    protected function between(Builder $query, ?string $from, ?string $to): void
    {
        if (filled($from)) {
            $query->where('created_at', '>=', Carbon::parse($from)->startOfDay());
        }

        if (filled($to)) {
            $query->where('created_at', '<=', Carbon::parse($to)->endOfDay());
        }
    }

    #[Scope]
    protected function search(Builder $query, ?string $term): void
    {
        if (blank($term)) {
            return;
        }

        $like = '%'.$term.'%';

        $query->where(function (Builder $inner) use ($like): void {
            $inner->where('actor_email', 'like', $like)
                ->orWhere('ip', 'like', $like)
                ->orWhere('subject_type', 'like', $like);
        });
    }
}
