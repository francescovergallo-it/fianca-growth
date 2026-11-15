<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectEmailLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'sent_by',
        'recipient_email',
        'cc_emails',
        'subject',
        'report_scope',
        'has_csv_attachment',
        'has_xlsx_attachment',
        'sent_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'has_csv_attachment' => 'boolean',
            'has_xlsx_attachment' => 'boolean',
            'sent_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
