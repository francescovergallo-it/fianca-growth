<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Registro delle interazioni con i provider AI.
 *
 * `prompt_sent` contiene il prompt GIÀ MASCHERATO da AiGateway: è quanto è
 * davvero uscito dal server, non il testo originale.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int|null $project_id
 * @property int|null $client_id
 * @property int|null $user_id
 * @property string $interaction_type
 * @property string|null $purpose
 * @property string $prompt_sent
 * @property string|null $response_received
 * @property string $model_used
 * @property string $provider
 * @property bool $was_redacted
 * @property array<string, int>|null $redaction_summary
 * @property int|null $tokens_input
 * @property int|null $tokens_output
 * @property int|null $duration_ms
 * @property string $status
 * @property string|null $error_message
 * @property string|null $user_feedback
 * @property Carbon|null $created_at
 */
class AiInteraction extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'client_id',
        'user_id',
        'interaction_type',
        'purpose',
        'prompt_sent',
        'response_received',
        'model_used',
        'provider',
        'was_redacted',
        'redaction_summary',
        'tokens_input',
        'tokens_output',
        'duration_ms',
        'status',
        'error_message',
        'cost_estimated',
        'user_feedback',
    ];

    protected function casts(): array
    {
        return [
            'cost_estimated' => 'decimal:4',
            'was_redacted' => 'boolean',
            'redaction_summary' => 'array',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
