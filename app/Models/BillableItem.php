<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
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

    public function kindLabel(): string
    {
        return self::KIND_LABELS[$this->kind] ?? $this->kind;
    }

    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->where('status', self::STATUS_PENDING);
    }
}
