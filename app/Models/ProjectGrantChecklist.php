<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectGrantChecklist extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'document_name',
        'description',
        'status',
        'due_date',
        'delivered_at',
        'google_drive_file_id',
        'google_drive_file_url',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'delivered_at' => 'date',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
