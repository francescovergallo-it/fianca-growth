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
 * Il mandato professionale: a quali condizioni si lavora.
 *
 * Le condizioni sono **congelate** qui dentro, copiate dal listino al momento
 * in cui il mandato nasce. Se le leggesse dal listino a ogni calcolo,
 * ritoccare un listino cambierebbe retroattivamente quanto deve un cliente che
 * ha firmato un anno fa — e nessuno se ne accorgerebbe fino alla
 * contestazione.
 *
 * @property int $id
 * @property int $client_id
 * @property int|null $sold_by
 * @property int|null $credited_to
 * @property string $code
 * @property string $scope
 * @property string $status
 * @property float $setup_fee
 * @property float $success_fee_minimum
 * @property string $bracket_mode
 * @property bool|null $reporting_included
 * @property float|null $reporting_fee
 * @property array<int, array<string, mixed>>|null $brackets
 * @property Carbon|null $signed_at
 * @property Carbon|null $sent_at
 * @property Carbon|null $valid_from
 * @property Carbon|null $valid_until
 */
class Mandate extends Model
{
    use BelongsToTenant;

    /** Preparato, non ancora mandato al cliente. */
    public const STATUS_DRAFT = 'draft';

    /** Mandato al cliente, in attesa di firma. */
    public const STATUS_SENT = 'sent';

    /** Firmato: da qui si può lavorare. */
    public const STATUS_SIGNED = 'signed';

    /** Il cliente ha detto no. */
    public const STATUS_DECLINED = 'declined';

    /** Ritirato da noi. */
    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        self::STATUS_DRAFT => 'Bozza',
        self::STATUS_SENT => 'Inviato, in attesa di firma',
        self::STATUS_SIGNED => 'Firmato',
        self::STATUS_DECLINED => 'Rifiutato dal cliente',
        self::STATUS_CANCELLED => 'Annullato',
    ];

    /** Copre una misura sola. */
    public const SCOPE_SINGLE = 'single';

    /**
     * Copre più misure.
     *
     * È la forma che si usa davvero: si firma una volta e si lavora su più
     * bandi, invece di far firmare un mandato a ogni opportunità.
     */
    public const SCOPE_FRAMEWORK = 'framework';

    /**
     * @var array<string, string>
     */
    public const SCOPE_LABELS = [
        self::SCOPE_SINGLE => 'Singola misura',
        self::SCOPE_FRAMEWORK => 'Quadro (più misure)',
    ];

    public const SIGNATURE_DIGITAL = 'digital';

    public const SIGNATURE_PAPER = 'paper';

    protected $fillable = [
        'sold_by',
        'credited_to',
        'tenant_id',
        'client_id',
        'code',
        'scope',
        'grant_program_id',
        'status',
        'fee_schedule_id',
        'setup_fee',
        'success_fee_minimum',
        'bracket_mode',
        'reporting_included',
        'reporting_fee',
        'brackets',
        'valid_from',
        'valid_until',
        'sent_at',
        'signed_at',
        'signed_by_name',
        'signature_method',
        'document_id',
        'conditions_note',
        'resolution_note',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'setup_fee' => 'float',
            'success_fee_minimum' => 'float',
            'reporting_included' => 'boolean',
            'reporting_fee' => 'float',
            'brackets' => 'array',
            'valid_from' => 'date',
            'valid_until' => 'date',
            'sent_at' => 'datetime',
            'signed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    /** @return BelongsTo<FeeSchedule, $this> */
    public function feeSchedule(): BelongsTo
    {
        return $this->belongsTo(FeeSchedule::class, 'fee_schedule_id');
    }

    /** @return HasMany<GrantApplication, $this> */
    public function applications(): HasMany
    {
        return $this->hasMany(GrantApplication::class);
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'document_id');
    }

    public function isSigned(): bool
    {
        return $this->status === self::STATUS_SIGNED;
    }

    /**
     * Firmato **e** nel suo periodo di validità.
     *
     * Le due cose sono diverse: un mandato scaduto resta firmato, ma non
     * copre più niente. Usare `isSigned()` dove serve questa risposta
     * farebbe lavorare su un mandato finito.
     */
    public function isActiveOn(?Carbon $date = null): bool
    {
        if (! $this->isSigned()) {
            return false;
        }

        $date ??= Carbon::today();

        if ($this->valid_from !== null && $date->lt($this->valid_from)) {
            return false;
        }

        return $this->valid_until === null || $date->lte($this->valid_until);
    }

    /**
     * Copre questo bando?
     *
     * Un mandato quadro copre tutto; uno singolo solo il suo bando. Un
     * mandato singolo senza bando indicato non copre niente: è una bozza
     * incompleta, e trattarla come valida sbloccherebbe pratiche su cui non
     * è stato concordato nulla.
     */
    public function covers(?int $programId): bool
    {
        if ($this->scope === self::SCOPE_FRAMEWORK) {
            return true;
        }

        return $this->grant_program_id !== null && $this->grant_program_id === $programId;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function scopeLabel(): string
    {
        return self::SCOPE_LABELS[$this->scope] ?? $this->scope;
    }

    #[Scope]
    protected function signed(Builder $query): void
    {
        $query->where('status', self::STATUS_SIGNED);
    }

    /**
     * Il prossimo codice progressivo: MND-0001.
     */
    public static function nextCode(): string
    {
        $ultimo = static::withoutTenancy()
            ->where('code', 'like', 'MND-%')
            ->orderByDesc('id')
            ->value('code');

        $numero = $ultimo === null
            ? 0
            : (int) str_replace('MND-', '', (string) $ultimo);

        return sprintf('MND-%04d', $numero + 1);
    }
}
