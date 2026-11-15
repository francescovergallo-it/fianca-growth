<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Intervention extends Model
{
    use SoftDeletes;

    public const STATUSES = ['proposed', 'confirmed', 'in_progress', 'done', 'skipped'];

    public const PRIORITY_LABELS = [
        1 => 'Immediato',
        2 => 'Breve termine',
        3 => 'Medio termine',
        4 => 'Strutturale',
    ];

    public const PRIORITY_COLORS = [
        1 => '#C00000',
        2 => '#C55A11',
        3 => '#7B5E00',
        4 => '#375623',
    ];

    protected $fillable = [
        'project_id',
        'sequence_number',
        'process_codes',
        'priority_level',
        'functional_area',
        'area_code',
        'operator_name',
        'title',
        'body',
        'rationale',
        'deadline_date',
        'status',
        'priority_overridden',
        'source',
        'ai_confidence',
        'ai_generated_at',
    ];

    protected function casts(): array
    {
        return [
            'deadline_date' => 'date',
            'priority_overridden' => 'boolean',
            'ai_generated_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function priorityLabel(): string
    {
        return self::PRIORITY_LABELS[$this->priority_level] ?? 'N/D';
    }
}
