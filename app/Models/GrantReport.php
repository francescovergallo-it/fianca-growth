<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Un SAL o una rendicontazione finale.
 *
 * Lo stato `inviato` è quello che congela le spese incluse: da quel momento
 * non si modificano più senza una comunicazione all'ente. Finché il SAL è in
 * bozza, le spese restano libere.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_application_id
 * @property int|null $grant_report_template_id
 * @property string $kind
 * @property int $sequence
 * @property Carbon $reference_date
 * @property float $reported_amount
 * @property float|null $requested_amount
 * @property string $status
 * @property Carbon|null $submitted_at
 * @property string|null $notes
 * @property array<int, array<string, mixed>>|null $generated_files
 * @property int|null $generated_by
 * @property Carbon|null $generated_at
 */
class GrantReport extends Model
{
    use BelongsToTenant;
    use HasFactory;

    public const KIND_INTERIM = 'interim';

    public const KIND_FINAL = 'final';

    public const STATUS_DRAFT = 'bozza';

    public const STATUS_GENERATED = 'generato';

    /** Inviato all'ente: le spese incluse sono congelate. */
    public const STATUS_SUBMITTED = 'inviato';

    protected $fillable = [
        'tenant_id',
        'grant_application_id',
        'grant_report_template_id',
        'kind',
        'sequence',
        'reference_date',
        'reported_amount',
        'requested_amount',
        'status',
        'submitted_at',
        'notes',
        'generated_files',
        'generated_by',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'reference_date' => 'date',
            'submitted_at' => 'date',
            'reported_amount' => 'float',
            'requested_amount' => 'float',
            'generated_files' => 'array',
            'generated_at' => 'datetime',
            'sequence' => 'integer',
        ];
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /** @return BelongsTo<GrantReportTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(GrantReportTemplate::class, 'grant_report_template_id');
    }

    /** @return BelongsTo<User, $this> */
    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    /**
     * Spese incluse, con l'importo rendicontato sulla pivot.
     *
     * L'importo sta sulla pivot perché la stessa fattura può essere
     * rendicontata in parte su un SAL e in parte sul finale.
     *
     * @return BelongsToMany<Expense, $this>
     */
    public function expenses(): BelongsToMany
    {
        return $this->belongsToMany(Expense::class, 'grant_report_expenses')
            ->withPivot(['reported_amount', 'note'])
            ->withTimestamps();
    }

    public function kindLabel(): string
    {
        return match ($this->kind) {
            self::KIND_INTERIM => 'SAL '.$this->sequence,
            self::KIND_FINAL => 'Rendicontazione finale',
            default => $this->kind,
        };
    }

    public function statusLabel(): string
    {
        return self::statusOptions()[$this->status] ?? $this->status;
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_DRAFT => 'Bozza',
            self::STATUS_GENERATED => 'File generati',
            self::STATUS_SUBMITTED => 'Inviato all\'ente',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function kindOptions(): array
    {
        return [
            self::KIND_INTERIM => 'SAL',
            self::KIND_FINAL => 'Rendicontazione finale',
        ];
    }

    /**
     * Le spese incluse sono congelate.
     */
    public function isFrozen(): bool
    {
        return $this->status === self::STATUS_SUBMITTED;
    }

    /**
     * @param  Builder<GrantReport>  $query
     */
    #[Scope]
    protected function submitted(Builder $query): void
    {
        $query->where('status', self::STATUS_SUBMITTED);
    }
}
