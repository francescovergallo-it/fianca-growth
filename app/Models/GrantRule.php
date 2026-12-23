<?php

namespace App\Models;

use App\Enums\GrantRuleType;
use App\Enums\RuleSeverity;
use App\Enums\ValidationState;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Regola parametrica di un bando.
 *
 * Il codice sa COME verificare una regola di un certo tipo. QUALE regola valga
 * per un bando è questa riga: i numeri stanno in `params`, l'ambito in
 * `scope`, il testo che l'operatore legge in `message`.
 *
 * Nessun `if` nel codice conosce una percentuale.
 *
 * @property int $id
 * @property int $grant_program_id
 * @property GrantRuleType $type
 * @property array<string, mixed>|null $scope
 * @property array<string, mixed>|null $params
 * @property string $message
 * @property string|null $source
 * @property string|null $note
 * @property RuleSeverity $severity
 * @property bool $is_active
 * @property int $sort_order
 * @property ValidationState|null $validation_state
 * @property int|null $validated_by
 * @property Carbon|null $validated_at
 * @property-read GrantProgram|null $program
 */
class GrantRule extends Model
{
    use HasFactory;

    protected $fillable = [
        'grant_program_id',
        'type',
        'scope',
        'params',
        'message',
        'source',
        'note',
        'severity',
        'is_active',
        'sort_order',
        'validation_state',
        'validated_by',
        'validated_at',
    ];

    protected function casts(): array
    {
        return [
            'type' => GrantRuleType::class,
            'scope' => 'array',
            'params' => 'array',
            'severity' => RuleSeverity::class,
            'is_active' => 'boolean',
            'validation_state' => ValidationState::class,
            'validated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    /** @return BelongsTo<User, $this> */
    public function validatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    /**
     * Legge un parametro numerico.
     *
     * Restituisce null quando il parametro manca, invece di assumere zero:
     * una regola «quota minima 0%» sarebbe sempre soddisfatta e passerebbe
     * inosservata, mentre una regola senza parametro va segnalata.
     */
    public function param(string $key): ?float
    {
        $value = $this->params[$key] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    public function stringParam(string $key): ?string
    {
        $value = $this->params[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Codici dei capitoli su cui la regola si applica.
     *
     * @return array<int, string>
     */
    public function scopedCategoryCodes(): array
    {
        $codes = $this->scope['category_codes'] ?? [];

        if (! is_array($codes)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn ($code): string => is_scalar($code) ? (string) $code : '',
            $codes
        )));
    }

    public function scopedThresholdGroup(): ?string
    {
        $group = $this->scope['threshold_group'] ?? null;

        return is_string($group) && $group !== '' ? $group : null;
    }

    /**
     * Vero se la regola non ha i parametri che il suo tipo richiede.
     *
     * Una regola così non verifica nulla: resterebbe muta senza che nessuno se
     * ne accorga, ed è il peggiore dei casi. L'interfaccia la segnala.
     */
    public function isIncomplete(): bool
    {
        foreach ($this->type->requiredParams() as $key) {
            $value = $this->params[$key] ?? null;

            if ($value === null || $value === '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Impronta di ciò che la regola pretende.
     *
     * Chi supera un blocco lo fa su quei numeri: se cambiano, il superamento
     * non vale più.
     */
    public function fingerprint(): string
    {
        $codes = $this->scopedCategoryCodes();
        sort($codes);

        return hash('sha256', (string) json_encode([
            $this->type->value,
            $codes,
            $this->scopedThresholdGroup(),
            $this->param('percent'),
            $this->param('amount'),
        ]));
    }

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
