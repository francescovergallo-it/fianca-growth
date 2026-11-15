<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InterventionReport extends Model
{
    protected $fillable = [
        'project_id',
        'report_name',
        'filter_areas',
        'filter_levels',
        'filter_status',
        'client_name',
        'report_period',
        'consultant_note',
        'intervention_count',
        'pdf_path',
        'generated_by',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'filter_areas' => 'array',
            'filter_levels' => 'array',
            'filter_status' => 'array',
            'generated_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }
}
