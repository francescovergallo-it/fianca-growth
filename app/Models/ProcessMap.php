<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProcessMap extends Model
{
    use HasFactory;

    protected $table = 'processes';

    protected $fillable = [
        'project_id',
        'process_number',
        'org_chart_id',
        'client_operator_id',
        'kind',
        'code',
        'parent_process_id',
        'area',
        'name',
        'operator_name',
        'functional_area',
        'geographic_area',
        'target_customers',
        'requests_summary',
        'recurring_tasks',
        'trigger_event',
        'participants_by_step',
        'documents_modules',
        'improvement_opportunities',
        'description',
        'owner_role',
        'has_written_procedure',
        'input_description',
        'output_description',
        'tools_used',
        'criticalities',
        'site_id',
        'is_centralized',
        'consultant_observations',
    ];

    protected function casts(): array
    {
        return [
            'is_centralized' => 'boolean',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(ClientSite::class, 'site_id');
    }

    public function orgChart(): BelongsTo
    {
        return $this->belongsTo(ProjectOrgChart::class, 'org_chart_id');
    }

    public function clientOperator(): BelongsTo
    {
        return $this->belongsTo(ClientOperator::class, 'client_operator_id');
    }

    public function parentProcess(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_process_id');
    }

    public function childProcedures(): HasMany
    {
        return $this->hasMany(self::class, 'parent_process_id');
    }
}
