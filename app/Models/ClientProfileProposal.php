<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Le modifiche ai dati aziendali proposte dal cliente.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $client_id
 * @property array<string, string|null> $proposed_changes Solo i campi diversi dalla scheda.
 * @property int $revision
 * @property string $status
 * @property array<int, string>|null $accepted_fields
 * @property string|null $review_note
 * @property int|null $submitted_by
 * @property Carbon|null $submitted_at
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property-read User|null $submitter
 */
class ClientProfileProposal extends Model
{
    use BelongsToTenant;

    public const STATUS_PENDING = 'pending';

    public const STATUS_REVIEWED = 'reviewed';

    protected $fillable = [
        'tenant_id', 'client_id', 'proposed_changes', 'revision', 'status', 'accepted_fields',
        'review_note', 'submitted_by', 'submitted_at', 'reviewed_by', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'proposed_changes' => 'array',
            'accepted_fields' => 'array',
            'revision' => 'integer',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }
}
