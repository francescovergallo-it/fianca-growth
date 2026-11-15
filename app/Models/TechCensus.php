<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TechCensus extends Model
{
    use HasFactory;

    protected $table = 'tech_census';

    protected $fillable = [
        'project_id',
        'planning_stage',
        'tool_category',
        'asset_domain',
        'tool_name',
        'service_type',
        'startup_cost',
        'maintenance_cost',
        'commercial_contact',
        'vendor_company',
        'existing_software',
        'existing_hardware',
        'backup_systems',
        'cloud_external_services',
        'quote_file_path',
        'quote_file_name',
        'is_present',
        'is_configured',
        'is_actively_used',
        'integration_with',
        'criticality_reference',
        'gap_notes',
        'recommendation',
    ];

    protected function casts(): array
    {
        return [
            'is_present' => 'boolean',
            'is_configured' => 'boolean',
            'is_actively_used' => 'boolean',
            'startup_cost' => 'decimal:2',
            'maintenance_cost' => 'decimal:2',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
