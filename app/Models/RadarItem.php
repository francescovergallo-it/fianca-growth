<?php

namespace App\Models;

use App\Enums\GrantDeadlineType;
use App\Enums\GrantProgramStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Un avviso trovato dal radar su una fonte pubblica.
 *
 * Non è un bando del catalogo: è quello che una pagina web dice di sé,
 * classificato da espressioni regolari. Diventa bozza nel catalogo solo
 * quando un amministratore lo promuove (RadarPromotionService).
 *
 * @property int $id
 * @property string $uid
 * @property string $source_key
 * @property string|null $source_name
 * @property string|null $level
 * @property string $title
 * @property string $url
 * @property string|null $summary
 * @property string|null $body
 * @property Carbon|null $published_on
 * @property Carbon|null $deadline_on
 * @property GrantDeadlineType|null $deadline_type
 * @property array<int, string>|null $themes
 * @property string|null $category
 * @property float $score
 * @property array<string, float>|null $score_detail
 * @property string|null $notice_status
 * @property string|null $content_hash
 * @property Carbon|null $first_seen_at
 * @property Carbon|null $last_checked_at
 * @property Carbon|null $last_changed_at
 * @property string $status
 * @property string|null $discard_reason
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property int|null $grant_program_id
 * @property array<string, mixed>|null $sheet
 * @property Carbon|null $sheet_generated_at
 */
class RadarItem extends Model
{
    public const STATUS_NEW = 'nuovo';

    /** Già visto, ma il testo è cambiato: una proroga, una rettifica. */
    public const STATUS_UPDATED = 'aggiornato';

    public const STATUS_SEEN = 'visto';

    public const STATUS_DISCARDED = 'scartato';

    public const STATUS_PROMOTED = 'promosso';

    public const STATUS_EXPIRED = 'scaduto';

    /** Gli stati che chiedono ancora una decisione a qualcuno. */
    public const OPEN_STATUSES = [self::STATUS_NEW, self::STATUS_UPDATED, self::STATUS_SEEN];

    protected $fillable = [
        'uid',
        'source_key',
        'source_name',
        'level',
        'title',
        'url',
        'summary',
        'body',
        'published_on',
        'deadline_on',
        'deadline_type',
        'themes',
        'category',
        'score',
        'score_detail',
        'notice_status',
        'content_hash',
        'first_seen_at',
        'last_checked_at',
        'last_changed_at',
        'status',
        'discard_reason',
        'reviewed_by',
        'reviewed_at',
        'grant_program_id',
        'sheet',
        'sheet_generated_at',
    ];

    protected function casts(): array
    {
        return [
            'published_on' => 'date',
            'deadline_on' => 'date',
            'deadline_type' => GrantDeadlineType::class,
            'themes' => 'array',
            'score' => 'float',
            'score_detail' => 'array',
            'first_seen_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'last_changed_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'sheet' => 'array',
            'sheet_generated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function grantProgram(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class);
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Il bando che il PROPRIO studio ha creato da questo avviso.
     *
     * Il radar è comune, i cataloghi no: `status` e `grant_program_id` dicono
     * che qualcuno lo ha portato nel suo catalogo, non che ci sia nel nostro.
     *
     * @return HasOne<GrantProgram, $this>
     */
    public function cataloguedProgram(): HasOne
    {
        return $this->hasOne(GrantProgram::class);
    }

    /**
     * La scelta del PROPRIO studio su questo avviso.
     *
     * @return HasOne<RadarFollow, $this>
     */
    public function follow(): HasOne
    {
        return $this->hasOne(RadarFollow::class);
    }

    /**
     * Lo stato visto dal proprio studio.
     */
    public function statusHere(): string
    {
        if ($this->cataloguedProgram !== null) {
            return self::STATUS_PROMOTED;
        }

        if ($this->status !== self::STATUS_PROMOTED) {
            return $this->status;
        }

        // Preso da un altro studio: qui è ancora da decidere, se non è scaduto.
        return ($this->daysToDeadline() ?? 0) < 0 ? self::STATUS_EXPIRED : self::STATUS_SEEN;
    }

    /**
     * Da decidere, per il proprio studio.
     *
     * @param  Builder<RadarItem>  $query
     * @return Builder<RadarItem>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query
            ->where(fn (Builder $q) => $q
                ->whereIn('status', self::OPEN_STATUSES)
                ->orWhere(fn (Builder $elsewhere) => $elsewhere
                    ->where('status', self::STATUS_PROMOTED)
                    ->where(fn (Builder $d) => $d->whereNull('deadline_on')
                        ->orWhereDate('deadline_on', '>=', Carbon::today()))))
            ->whereDoesntHave('cataloguedProgram');
    }

    /**
     * Senza una data, e la pagina non dice che si va a esaurimento.
     *
     * @param  Builder<RadarItem>  $query
     * @return Builder<RadarItem>
     */
    public function scopeDeadlineToCheck(Builder $query): Builder
    {
        return $query->whereNull('deadline_on')
            ->where(fn (Builder $q) => $q->whereNull('deadline_type')
                ->orWhere('deadline_type', '!=', GrantDeadlineType::UntilExhausted->value))
            ->where(fn (Builder $q) => $q->whereNull('notice_status')->orWhere('notice_status', '!=', 'chiuso'));
    }

    public function needsDeadlineCheck(): bool
    {
        return $this->deadline_on === null
            && $this->deadline_type !== GrantDeadlineType::UntilExhausted
            && $this->notice_status !== 'chiuso';
    }

    /**
     * Lo stato letto sulla pagina; nullo se la pagina non lo dice.
     */
    public function programStatus(): ?GrantProgramStatus
    {
        return match ($this->notice_status) {
            'sospeso' => GrantProgramStatus::Suspended,
            'chiuso' => GrantProgramStatus::Closed,
            'aperto', 'prorogato' => GrantProgramStatus::Open,
            default => null,
        };
    }

    public function isOpen(): bool
    {
        return in_array($this->statusHere(), self::OPEN_STATUSES, true);
    }

    /**
     * Giorni alla scadenza; negativi se passata, nulli se il testo non la dice.
     */
    public function daysToDeadline(): ?int
    {
        if ($this->deadline_on === null) {
            return null;
        }

        return (int) Carbon::today()->diffInDays($this->deadline_on, false);
    }
}
