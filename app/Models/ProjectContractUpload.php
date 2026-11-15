<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProjectContractUpload extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'uploaded_by',
        'original_filename',
        'storage_path',
        'mime_type',
        'processing_status',
        'extracted_json',
        'suggested_changes_json',
        'context_notes',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'extracted_json' => 'array',
            'suggested_changes_json' => 'array',
            'processed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function generatedActions(): HasMany
    {
        return $this->hasMany(ActionPlan::class, 'source_contract_upload_id');
    }
}
