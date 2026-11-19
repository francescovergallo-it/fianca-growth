<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un incasso: atteso o ricevuto.
 *
 * `due_at` e' la scadenza di incasso, `received_at` il giorno in cui il denaro
 * e' arrivato. Due colonne e non una, perche' con una sola non si puo'
 * rispondere a «cosa doveva entrare questo mese e non e' entrato» - che e'
 * l'unica domanda per cui questa tabella esiste.
 *
 * @property int $id
 * @property int $billable_item_id
 * @property float $amount
 * @property Carbon|null $due_at
 * @property Carbon|null $received_at
 * @property int|null $confirmed_by
 * @property string|null $method
 * @property string|null $reference
 */
class BillablePayment extends Model
{
    use BelongsToTenant;

    /**
     * @var array<string, string>
     */
    public const METHODS = [
        'bonifico' => 'Bonifico',
        'carta' => 'Carta',
        'contanti' => 'Contanti',
        'altro' => 'Altro',
    ];

    protected $fillable = [
        'tenant_id',
        'billable_item_id',
        'client_id',
        'amount',
        'due_at',
        'received_at',
        'method',
        'reference',
        'notes',
        'confirmed_by',
        'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'due_at' => 'date',
            'received_at' => 'date',
            'confirmed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<BillableItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(BillableItem::class, 'billable_item_id');
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<User, $this> */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function isReceived(): bool
    {
        return $this->received_at !== null;
    }

    /**
     * Atteso e in ritardo.
     *
     * Una scadenza di incasso **oggi** non e' un ritardo: il bonifico puo'
     * arrivare in giornata, e segnalarlo la mattina manderebbe a sollecitare
     * un cliente puntuale.
     */
    public function isOverdue(?Carbon $reference = null): bool
    {
        if ($this->isReceived() || $this->due_at === null) {
            return false;
        }

        return $this->due_at->lt(($reference ?? Carbon::today())->startOfDay());
    }

    #[Scope]
    protected function received(Builder $query): void
    {
        $query->whereNotNull('received_at');
    }

    #[Scope]
    protected function expected(Builder $query): void
    {
        $query->whereNull('received_at');
    }
}
