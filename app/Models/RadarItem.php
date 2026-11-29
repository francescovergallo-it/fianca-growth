<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
     * @param  Builder<RadarItem>  $query
     * @return Builder<RadarItem>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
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
