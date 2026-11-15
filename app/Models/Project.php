<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Project extends Model
{
    use BelongsToTenant, HasFactory, SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'client_id',
        'parent_project_id',
        'grant_reference_id',
        'name',
        'cig_code',
        'description',
        'process_coding_convention',
        'total_investment_amount',
        'intervention_amount',
        'final_reporting_due_date',
        'current_phase',
        'status',
        'start_date',
        'expected_end_date',
        'actual_end_date',
        'google_drive_folder_id',
        'last_visura_drive_file_id',
        'last_visura_synced_at',
        'visura_sync_status',
        'grant_practice_analysis_status',
        'grant_practice_analysis_error',
        'grant_practice_analysis_completed_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'expected_end_date' => 'date',
            'actual_end_date' => 'date',
            'total_investment_amount' => 'decimal:2',
            'intervention_amount' => 'decimal:2',
            'final_reporting_due_date' => 'date',
            'last_visura_synced_at' => 'datetime',
            'grant_practice_analysis_completed_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function parentProject(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'parent_project_id');
    }

    public function grantReference(): BelongsTo
    {
        return $this->belongsTo(GrantReference::class, 'grant_reference_id');
    }

    public function childProjects(): HasMany
    {
        return $this->hasMany(Project::class, 'parent_project_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function surveyResponses(): HasMany
    {
        return $this->hasMany(SurveyResponse::class);
    }

    public function techCensusEntries(): HasMany
    {
        return $this->hasMany(TechCensus::class);
    }

    public function digitalChannels(): HasMany
    {
        return $this->hasMany(DigitalChannel::class);
    }

    public function processes(): HasMany
    {
        return $this->hasMany(ProcessMap::class);
    }

    public function interventions(): HasMany
    {
        return $this->hasMany(Intervention::class);
    }

    public function interventionReports(): HasMany
    {
        return $this->hasMany(InterventionReport::class);
    }

    public function complianceStatuses(): HasMany
    {
        return $this->hasMany(ComplianceStatus::class);
    }

    public function phases(): HasMany
    {
        return $this->hasMany(ProjectPhase::class);
    }

    public function actionPlans(): HasMany
    {
        return $this->hasMany(ActionPlan::class);
    }

    public function timeEntries(): HasMany
    {
        return $this->hasMany(TimeEntry::class);
    }

    public function aiInteractions(): HasMany
    {
        return $this->hasMany(AiInteraction::class);
    }

    public function emailLogs(): HasMany
    {
        return $this->hasMany(ProjectEmailLog::class);
    }

    public function grantChecklists(): HasMany
    {
        return $this->hasMany(ProjectGrantChecklist::class);
    }

    public function contractUploads(): HasMany
    {
        return $this->hasMany(ProjectContractUpload::class);
    }

    public function orgCharts(): HasMany
    {
        return $this->hasMany(ProjectOrgChart::class);
    }
}
