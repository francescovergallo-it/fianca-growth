<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ActionPlan extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'parent_action_plan_id',
        'source_contract_upload_id',
        'title',
        'description',
        'expected_output',
        'planned_days',
        'contractual_scope',
        'contractual_quote_item',
        'is_generated_from_contract',
        'responsible',
        'role',
        'normative_ref_id',
        'priority',
        'status',
        'progress_percentage',
        'kpi_target',
        'kpi_actual',
        'due_date',
        'completed_date',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'completed_date' => 'date',
            'progress_percentage' => 'integer',
            'planned_days' => 'decimal:2',
            'is_generated_from_contract' => 'boolean',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function normativeReference(): BelongsTo
    {
        return $this->belongsTo(NormativeReference::class, 'normative_ref_id');
    }

    public function parentAction(): BelongsTo
    {
        return $this->belongsTo(ActionPlan::class, 'parent_action_plan_id');
    }

    public function childActions(): HasMany
    {
        return $this->hasMany(ActionPlan::class, 'parent_action_plan_id');
    }

    public function sourceContractUpload(): BelongsTo
    {
        return $this->belongsTo(ProjectContractUpload::class, 'source_contract_upload_id');
    }
}
