<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Una versione del piano investimenti.
 *
 * Il piano non si sovrascrive: una variante crea una versione nuova. La
 * domanda presentata all'ente conteneva certi numeri, e in rendicontazione va
 * dimostrato lo scostamento rispetto a ciò che era stato APPROVATO — non
 * rispetto all'ultima modifica fatta da qualcuno.
 *
 * @property int $id
 * @property int $grant_application_id
 * @property int $version_number
 * @property string $kind
 * @property Carbon|null $effective_from
 * @property string|null $reason
 * @property bool $is_current
 * @property string $source
 * @property bool $is_draft
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property-read GrantApplication|null $application
 * @property-read Collection<int, InvestmentPlanItem> $items
 */
class InvestmentPlanVersion extends Model
{
    use HasFactory;

    /** Il piano inviato all'ente con la domanda. */
    public const KIND_SUBMITTED = 'submitted';

    /** Il piano come ammesso dal provvedimento di concessione. */
    public const KIND_ADMITTED = 'admitted';

    /** Variante successiva alla concessione. */
    public const KIND_VARIANT = 'variant';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_AI = 'ai_extraction';

    public const SOURCE_EXCEL = 'excel_import';

    protected $fillable = [
        'grant_application_id',
        'version_number',
        'kind',
        'effective_from',
        'reason',
        'is_current',
        'source',
        'is_draft',
        'confirmed_by',
        'confirmed_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'is_current' => 'boolean',
            'is_draft' => 'boolean',
            'confirmed_at' => 'datetime',
            'version_number' => 'integer',
        ];
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /** @return HasMany<InvestmentPlanItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(InvestmentPlanItem::class)
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function kindLabel(): string
    {
        return match ($this->kind) {
            self::KIND_SUBMITTED => 'Presentato',
            self::KIND_ADMITTED => 'Ammesso',
            self::KIND_VARIANT => 'Variante',
            default => $this->kind,
        };
    }

    public function sourceLabel(): string
    {
        return match ($this->source) {
            self::SOURCE_MANUAL => 'inserito a mano',
            self::SOURCE_AI => 'estratto dalla domanda con AI',
            self::SOURCE_EXCEL => 'importato da modello Excel',
            default => $this->source,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function kindOptions(): array
    {
        return [
            self::KIND_SUBMITTED => 'Presentato',
            self::KIND_ADMITTED => 'Ammesso',
            self::KIND_VARIANT => 'Variante',
        ];
    }

    /**
     * Totale previsto dal piano.
     */
    public function totalPlanned(): float
    {
        return (float) $this->items->sum('planned_amount');
    }

    /**
     * Totale previsto per capitolo di spesa.
     *
     * @return array<int, float>
     */
    public function totalsByCategory(): array
    {
        $totals = [];

        foreach ($this->items as $item) {
            $categoryId = (int) $item->grant_expense_category_id;
            $totals[$categoryId] = ($totals[$categoryId] ?? 0.0) + (float) $item->planned_amount;
        }

        return $totals;
    }

    /**
     * @param  Builder<InvestmentPlanVersion>  $query
     */
    #[Scope]
    protected function current(Builder $query): void
    {
        $query->where('is_current', true);
    }
}
