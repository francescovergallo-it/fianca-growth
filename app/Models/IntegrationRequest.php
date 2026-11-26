<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Una richiesta d'integrazione dalla Regione.
 *
 * La PEC arriva **al cliente**, non allo studio: è il punto debole del flusso
 * reale, perché la comunicazione arriva a chi non la sa leggere e il termine
 * decorre da quel momento. Il tempo fra l'arrivo e la lettura è tempo tolto
 * alla risposta.
 *
 * `received_at` è la data di **ricezione della PEC**, non di registrazione: il
 * termine decorre da quando l'ente ha scritto, e usare la data di
 * registrazione accorcerebbe il termine reale senza dirlo.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_application_id
 * @property Carbon $received_at
 * @property Carbon|null $due_date
 * @property string $status
 * @property string $origin
 * @property string|null $portal_reference
 */
class IntegrationRequest extends Model
{
    use BelongsToTenant;

    public const STATUS_RECEIVED = 'ricevuta';

    public const STATUS_IN_PROGRESS = 'in_lavorazione';

    public const STATUS_WAITING_CLIENT = 'in_attesa_cliente';

    public const STATUS_READY = 'pronta';

    public const STATUS_SENT = 'inviata';

    public const STATUS_CLOSED = 'chiusa';

    /** @var array<string, string> */
    public const STATUSES = [
        self::STATUS_RECEIVED => 'Ricevuta',
        self::STATUS_IN_PROGRESS => 'In lavorazione',
        self::STATUS_WAITING_CLIENT => 'In attesa dell\'impresa',
        self::STATUS_READY => 'Pronta da inviare',
        self::STATUS_SENT => 'Inviata',
        self::STATUS_CLOSED => 'Chiusa',
    ];

    public const ORIGIN_STUDIO = 'studio';

    public const ORIGIN_CLIENT = 'cliente';

    protected $fillable = [
        'tenant_id',
        'grant_application_id',
        'received_at',
        'pec_document_id',
        'portal_reference',
        'due_date',
        'subject',
        'status',
        'answered_at',
        'answer_document_id',
        'receipt_document_id',
        'origin',
        'notes',
        'created_by',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => self::STATUS_RECEIVED,
        'origin' => self::ORIGIN_STUDIO,
    ];

    protected function casts(): array
    {
        return [
            'received_at' => 'date',
            'due_date' => 'date',
            'answered_at' => 'date',
        ];
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /** @return HasMany<IntegrationRequestItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(IntegrationRequestItem::class)->orderBy('sort_order');
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function pecDocument(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'pec_document_id');
    }

    #[Scope]
    protected function openRequests(Builder $query): void
    {
        $query->whereNotIn('status', [self::STATUS_SENT, self::STATUS_CLOSED]);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED || $this->status === self::STATUS_SENT;
    }

    public function isFromClient(): bool
    {
        return $this->origin === self::ORIGIN_CLIENT;
    }

    /**
     * Quanti giorni restano al termine.
     *
     * Null quando il termine non è stato inserito: **non zero**, che
     * significherebbe «scade oggi» e farebbe comparire la richiesta in cima
     * all'elenco delle urgenze.
     */
    public function daysLeft(?Carbon $riferimento = null): ?int
    {
        if ($this->due_date === null) {
            return null;
        }

        return (int) ($riferimento ?? Carbon::today())->diffInDays($this->due_date, false);
    }

    public function isOverdue(?Carbon $riferimento = null): bool
    {
        $giorni = $this->daysLeft($riferimento);

        return $giorni !== null && $giorni < 0 && ! $this->isClosed();
    }

    /**
     * Gli elementi che deve fornire l'impresa, ancora da fornire.
     *
     * È quello che l'Area Cliente mostra come «cosa serve da te»: senza il
     * filtro il cliente vedrebbe anche le righe che non lo riguardano, e
     * chiederebbe conto di cose che non può fare.
     *
     * @return Collection<int, IntegrationRequestItem>
     */
    public function clientItems()
    {
        return $this->items()
            ->where('responsible', IntegrationRequestItem::RESPONSIBLE_COMPANY)
            ->where('status', IntegrationRequestItem::STATUS_REQUESTED)
            ->get();
    }

    /**
     * Tutti gli elementi sono stati forniti?
     *
     * Gli elementi `non_applicabile` contano come chiusi: sono una risposta
     * («questo non ci riguarda»), non un buco.
     */
    public function allItemsProvided(): bool
    {
        if ($this->items()->count() === 0) {
            return false;
        }

        return $this->items()
            ->where('status', IntegrationRequestItem::STATUS_REQUESTED)
            ->doesntExist();
    }

    /**
     * Il tenant si deriva dalla pratica.
     */
    protected static function booted(): void
    {
        static::creating(function (self $riga): void {
            if (blank($riga->tenant_id) && filled($riga->grant_application_id)) {
                $tenant = GrantApplication::withoutTenancy()
                    ->whereKey($riga->grant_application_id)
                    ->value('tenant_id');

                if (filled($tenant)) {
                    $riga->tenant_id = (string) $tenant;
                }
            }
        });
    }
}
