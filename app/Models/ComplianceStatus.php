<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ComplianceStatus extends Model
{
    use HasFactory;

    protected $table = 'compliance_status';

    protected $fillable = [
        'project_id',
        'normative_id',
        'status',
        'coverage_type',
        'evidence_status',
        'evidence',
        'document_links',
        'gap_description',
        'recommended_action',
        'priority',
        'phase_detected',
        'owner',
        'due_date',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function normativeReference(): BelongsTo
    {
        return $this->belongsTo(NormativeReference::class, 'normative_id');
    }
}
