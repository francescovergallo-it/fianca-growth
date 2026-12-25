<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Una comunicazione o PEC su una pratica, ricevuta o inviata.
 *
 * È solo un registro: Growth non spedisce niente all'ente. Lo vede lo studio.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_application_id
 * @property string $direction
 * @property string $channel
 * @property Carbon $communicated_at
 * @property string|null $counterpart
 * @property string $subject
 * @property string|null $protocol_number
 * @property string|null $notes
 * @property Carbon|null $reply_due_at
 * @property Carbon|null $replied_at
 */
class GrantCommunication extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    public const RECEIVED = 'ricevuta';

    public const SENT = 'inviata';

    public const DIRECTIONS = [self::RECEIVED => 'Ricevuta', self::SENT => 'Inviata'];

    public const CHANNELS = [
        'pec' => 'PEC',
        'portale' => 'Portale dell\'ente',
        'email' => 'Email',
        'raccomandata' => 'Raccomandata',
        'altro' => 'Altro',
    ];

    protected $fillable = [
        'tenant_id',
        'grant_application_id',
        'direction',
        'channel',
        'communicated_at',
        'counterpart',
        'subject',
        'protocol_number',
        'notes',
        'reply_due_at',
        'replied_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'communicated_at' => 'date',
            'reply_due_at' => 'date',
            'replied_at' => 'date',
        ];
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /** @return HasMany<GrantCommunicationFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(GrantCommunicationFile::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @param  Builder<GrantCommunication>  $query
     */
    #[Scope]
    protected function awaitingReply(Builder $query): void
    {
        $query->whereNotNull('reply_due_at')->whereNull('replied_at');
    }
}
