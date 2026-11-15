<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DigitalChannel extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'channel_stage',
        'channel_type',
        'is_active',
        'has_analytics',
        'has_strategy',
        'monthly_budget',
        'performance_notes',
        'gap_notes',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'has_analytics' => 'boolean',
            'has_strategy' => 'boolean',
            'monthly_budget' => 'decimal:2',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
