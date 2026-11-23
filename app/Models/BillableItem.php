<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Una voce da fatturare, registrata quando l'evento accade.
 *
 * La piattaforma non emette fatture: le emette l'hub. Qui si congela l'importo
 * con le condizioni del mandato nel momento in cui matura, perche' ricalcolarlo
 * mesi dopo su un listino cambiato produce un numero diverso che nessuno
 * riconosce.
 *
 * @property int $id
 * @property int $client_id
 * @property int|null $sold_by
 * @property int|null $credited_to
 * @property string $kind
 * @property float $amount
 * @property string $status
 * @property string|null $explanation
 * @property Carbon|null $invoiced_at
 * @property Carbon|null $due_at
 * @property string $description
 */
class BillableItem extends Model
{
    use BelongsToTenant;

    /** Dovuta a prescindere dall'esito, alla firma del mandato. */
    public const KIND_SETUP = 'istruttoria';

    /** Matura quando l'agevolazione e' concessa. */
    public const KIND_SUCCESS = 'success_fee';

    public const KIND_REPORTING = 'rendicontazione';

    /**
     * @var array<string, string>
     */
    public const KIND_LABELS = [
        self::KIND_SETUP => 'Istruttoria',
        self::KIND_SUCCESS => 'Compenso di successo',
        self::KIND_REPORTING => 'Rendicontazione',
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_INVOICED = 'invoiced';

    /** Incassata: la somma dei pagamenti RICEVUTI copre l'importo. */
    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'sold_by',
        'credited_to',
        'tenant_id',
        'client_id',
        'mandate_id',
        'grant_application_id',
        'kind',
        'description',
        'amount',
        'explanation',
        'status',
        'due_at',
        'invoiced_at',
        'invoice_reference',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'due_at' => 'date',
            'invoiced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<Mandate, $this> */
    public function mandate(): BelongsTo
    {
        return $this->belongsTo(Mandate::class);
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /**
     * Gli incassi, attesi e ricevuti.
     *
     * Righe e non colonne: un compenso si incassa spesso in piu' volte, e con
     * due colonne sulla voce il secondo incasso sovrascriverebbe il primo.
     *
     * @return HasMany<BillablePayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(BillablePayment::class, 'billable_item_id');
    }

    /**
     * Quanto e' stato davvero incassato su questa voce.
     */
    public function collectedAmount(): float
    {
        return round((float) $this->payments->whereNotNull('received_at')->sum('amount'), 2);
    }

    public function kindLabel(): string
    {
        return self::KIND_LABELS[$this->kind] ?? $this->kind;
    }

    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->where('status', self::STATUS_PENDING);
    }

    /**
     * Chi ha portato l'affare.
     *
     * @return BelongsTo<User, $this>
     */
    public function soldBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sold_by');
    }

    /**
     * A chi conta questo fatturato per gli obiettivi.
     *
     * @return BelongsTo<User, $this>
     */
    public function creditedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'credited_to');
    }
}
