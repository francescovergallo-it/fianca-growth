<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una norma della pagina Conformità: comune a tutti, o di un solo studio.
 *
 * Non usa `BelongsToTenant`: quel filtro nasconderebbe le norme comuni. Chi
 * legge passa da `availableTo()` con lo studio della commessa.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property string|null $applies_to
 * @property string $category
 * @property array<int, string>|null $applicable_sectors
 * @property array<int, string>|null $applicable_sizes
 * @property bool $is_mandatory
 */
class NormativeReference extends Model
{
    use HasFactory;

    /** Le norme comuni a tutti gli studi, come in `AppSetting`. */
    public const PLATFORM = '*';

    protected $attributes = [
        'tenant_id' => self::PLATFORM,
    ];

    protected $fillable = [
        'tenant_id',
        'code',
        'name',
        'description',
        'applies_to',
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

    /**
     * Le norme comuni e quelle dello studio indicato.
     *
     * @param  Builder<NormativeReference>  $query
     */
    #[Scope]
    protected function availableTo(Builder $query, string $tenantId): void
    {
        $query->whereIn($this->getTable().'.tenant_id', [self::PLATFORM, $tenantId]);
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
