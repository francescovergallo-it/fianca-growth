<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiInteraction extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'interaction_type',
        'prompt_sent',
        'response_received',
        'model_used',
        'tokens_input',
        'tokens_output',
        'cost_estimated',
        'user_feedback',
    ];

    protected function casts(): array
    {
        return [
            'cost_estimated' => 'decimal:4',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
