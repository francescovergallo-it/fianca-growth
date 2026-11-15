<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NormativeReference extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'description',
        'category',
        'applies_to_phases',
        'applicable_sectors',
        'applicable_sizes',
        'is_mandatory',
    ];

    protected function casts(): array
    {
        return [
            'applies_to_phases' => 'array',
            'applicable_sectors' => 'array',
            'applicable_sizes' => 'array',
            'is_mandatory' => 'boolean',
        ];
    }

    public function complianceStatuses(): HasMany
    {
        return $this->hasMany(ComplianceStatus::class, 'normative_id');
    }

    public function actionPlans(): HasMany
    {
        return $this->hasMany(ActionPlan::class, 'normative_ref_id');
    }
}
