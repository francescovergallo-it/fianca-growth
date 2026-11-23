<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una riga dell'estratto conto.
 *
 * Il suggerimento (`suggested_item_id`, `suggestion_confidence`,
 * `suggestion_reason`) **propone e non decide**: finché il supervisore non
 * conferma, non esiste nessun incasso. È la stessa regola del suggerimento del
 * capitolo di spesa, e per lo stesso motivo: un abbinamento sbagliato produce
 * un «incassato» plausibile, e lo si scopre quando il cliente che non ha
 * pagato riceve un sollecito in meno.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $bank_statement_id
 * @property Carbon|null $value_date
 * @property string $description
 * @property float $amount
 * @property string $direction
 * @property string $status
 * @property int|null $suggested_item_id
 * @property float|null $suggestion_confidence
 * @property string|null $suggestion_reason
 * @property array<int, array<string, mixed>>|null $other_candidates
 * @property int|null $billable_payment_id
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property-read BankStatement|null $statement
 * @property-read BillableItem|null $suggestedItem
 */
class BankStatementLine extends Model
{
    use BelongsToTenant;

    public const STATUS_UNMATCHED = 'unmatched';

    public const STATUS_SUGGESTED = 'suggested';

    public const STATUS_CONFIRMED = 'confirmed';

    /** Messa da parte: commissioni, giroconti, stipendi. */
    public const STATUS_IGNORED = 'ignored';

    public const DIRECTION_IN = 'incoming';

    public const DIRECTION_OUT = 'outgoing';

    protected $fillable = [
        'tenant_id',
        'bank_statement_id',
        'value_date',
        'description',
        'amount',
        'direction',
        'status',
        'suggested_item_id',
        'suggestion_confidence',
        'suggestion_reason',
        'other_candidates',
        'billable_payment_id',
        'confirmed_by',
        'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'value_date' => 'date',
            'amount' => 'float',
            'suggestion_confidence' => 'float',
            'other_candidates' => 'array',
            'confirmed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<BankStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(BankStatement::class, 'bank_statement_id');
    }

    /** @return BelongsTo<BillableItem, $this> */
    public function suggestedItem(): BelongsTo
    {
        return $this->belongsTo(BillableItem::class, 'suggested_item_id');
    }

    /** @return BelongsTo<BillablePayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(BillablePayment::class, 'billable_payment_id');
    }

    public function isIncoming(): bool
    {
        return $this->direction === self::DIRECTION_IN;
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::STATUS_CONFIRMED;
    }

    /**
     * Le righe che aspettano una decisione.
     *
     * @param  Builder<BankStatementLine>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->where('direction', self::DIRECTION_IN)
            ->whereIn('status', [self::STATUS_UNMATCHED, self::STATUS_SUGGESTED]);
    }

    /**
     * La fiducia, detta a parole.
     *
     * Una percentuale secca verrebbe letta come una probabilità: non lo è, è
     * il punteggio di una somiglianza fra un importo e un nome. Le tre fasce
     * dicono che cosa farne.
     */
    public function confidenceLabel(): ?string
    {
        if ($this->suggestion_confidence === null) {
            return null;
        }

        return match (true) {
            $this->suggestion_confidence >= 85 => 'Molto probabile',
            $this->suggestion_confidence >= 60 => 'Da controllare',
            default => 'Incerto',
        };
    }
}
