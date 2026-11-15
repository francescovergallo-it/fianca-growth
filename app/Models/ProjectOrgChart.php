<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectOrgChart extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'uploaded_by',
        'original_filename',
        'storage_path',
        'redrawn_storage_path',
        'redraw_status',
        'redraw_error',
        'redrawn_generated_at',
        'mime_type',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'redrawn_generated_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}

