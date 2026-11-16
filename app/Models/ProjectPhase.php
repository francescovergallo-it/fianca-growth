<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una fase del Metodo 4A su una commessa.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $project_id
 * @property string $phase
 * @property string $status
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 */
class ProjectPhase extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'phase',
        'status',
        'started_at',
        'completed_at',
        'ai_report_draft',
        'ai_report_reviewed',
        'ai_report_final',
        'ai_prompt_used',
        'ai_model_used',
        'google_drive_file_id',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
