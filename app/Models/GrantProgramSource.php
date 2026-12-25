<?php

namespace App\Models;

use App\Enums\GrantProgramStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una fonte ufficiale di un bando: pagina informativa, piattaforma, atto.
 *
 * Dice che cosa si legge là, non che cosa vale qui: sul bando decide una persona.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_program_id
 * @property string $role
 * @property string $name
 * @property string $url
 * @property bool $is_manual
 * @property bool $is_active
 * @property string|null $read_notice
 * @property GrantProgramStatus|null $read_status
 * @property Carbon|null $read_deadline
 * @property bool $read_exhaustion
 * @property bool $reopened_hint
 * @property string|null $read_excerpt
 * @property int|null $read_by
 * @property Carbon|null $last_checked_at
 * @property Carbon|null $last_success_at
 * @property string|null $last_error
 * @property int $failures
 * @property string|null $etag
 * @property string|null $last_modified
 * @property string|null $dismissed_token
 * @property string|null $baseline_text
 * @property string|null $page_text
 * @property array<int, string>|null $text_changes
 * @property-read GrantProgram|null $program
 * @property-read User|null $reader
 */
class GrantProgramSource extends Model
{
    use BelongsToTenant;

    public const INFO = 'info';

    public const PLATFORM = 'platform';

    public const ACT = 'act';

    public const ROLES = [
        self::INFO => 'Pagina informativa',
        self::PLATFORM => 'Piattaforma delle domande',
        self::ACT => 'Atto o PDF',
    ];

    /** Tutto tranne i testi delle pagine, che servono solo a chi le confronta. */
    public const LIGHT = [
        'id', 'tenant_id', 'grant_program_id', 'role', 'name', 'url', 'is_manual', 'is_active',
        'read_notice', 'read_status', 'read_deadline', 'read_exhaustion', 'reopened_hint', 'read_excerpt', 'read_by',
        'last_checked_at', 'last_success_at', 'last_error', 'failures', 'dismissed_token', 'text_changes',
    ];

    protected $attributes = [
        'is_manual' => false,
        'is_active' => true,
        'read_exhaustion' => false,
        'reopened_hint' => false,
        'failures' => 0,
    ];

    protected $fillable = [
        'tenant_id', 'grant_program_id', 'role', 'name', 'url', 'is_manual', 'is_active',
        'read_notice', 'read_status', 'read_deadline', 'read_exhaustion', 'reopened_hint', 'read_excerpt', 'read_by',
        'last_checked_at', 'last_success_at', 'last_error', 'failures', 'etag', 'last_modified',
        'dismissed_token', 'baseline_text', 'page_text', 'text_changes',
    ];

    protected function casts(): array
    {
        return [
            'is_manual' => 'boolean',
            'is_active' => 'boolean',
            'read_status' => GrantProgramStatus::class,
            'read_deadline' => 'date',
            'read_exhaustion' => 'boolean',
            'reopened_hint' => 'boolean',
            'last_checked_at' => 'datetime',
            'last_success_at' => 'datetime',
            'failures' => 'integer',
            'text_changes' => 'array',
        ];
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'read_by');
    }

    /** Riconosce la lettura: cambia solo se cambia quello che la fonte dice. */
    public function readingToken(): string
    {
        return hash('sha256', implode('|', [
            $this->id, $this->read_status?->value, $this->read_deadline?->toDateString(),
            (int) $this->read_exhaustion, (int) $this->reopened_hint,
        ]));
    }

    public function isDismissed(): bool
    {
        return $this->dismissed_token !== null && $this->dismissed_token === $this->readingToken();
    }

    /** Quello che si è letto finora vale per l'indirizzo di prima. */
    public function forgetReading(): self
    {
        return $this->forceFill([
            'read_notice' => null, 'read_status' => null, 'read_deadline' => null, 'read_exhaustion' => false,
            'reopened_hint' => false, 'read_excerpt' => null, 'read_by' => null, 'last_checked_at' => null,
            'last_success_at' => null, 'last_error' => null, 'failures' => 0, 'etag' => null, 'last_modified' => null,
            'dismissed_token' => null, 'baseline_text' => null, 'page_text' => null, 'text_changes' => null,
        ]);
    }

    /**
     * Il link ufficiale del bando è sempre una fonte, finché qualcuno non la toglie.
     */
    public static function followOfficialUrl(GrantProgram $program, ?string $previous = null): void
    {
        $url = trim((string) $program->official_url);

        if ($url === '' || $url === trim((string) $previous)) {
            return;
        }

        $sources = self::query()->withoutGlobalScopes()->where('grant_program_id', $program->id);

        if ((clone $sources)->where('url', $url)->exists()) {
            return;
        }

        $old = blank($previous) ? null : $sources->where('url', trim((string) $previous))->first();

        if ($old !== null) {
            $old->forgetReading()->forceFill(['url' => $url])->save();

            return;
        }

        self::query()->create([
            'tenant_id' => $program->tenant_id,
            'grant_program_id' => $program->id,
            'role' => self::INFO,
            'name' => 'Pagina ufficiale del bando',
            'url' => $url,
        ]);
    }
}
