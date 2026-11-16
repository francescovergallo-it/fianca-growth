<?php

namespace App\Models;

use App\Enums\NeedCategory;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Un bisogno dell'azienda.
 *
 * `origin_type` + `origin_id` risalgono a cio' che ha fatto emergere il
 * bisogno: un gap dell'Ascolto, un Intervento, una riga del Censimento
 * tecnologico. Senza quel riferimento, in sede di incontro col cliente non si
 * sa piu' perche' era stato scritto.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $client_id
 * @property NeedCategory $category
 * @property string $title
 * @property string|null $description
 * @property string $origin
 * @property string|null $origin_type
 * @property int|null $origin_id
 * @property string $priority
 * @property string $status
 * @property string|null $notes
 */
class ClientNeed extends Model
{
    use BelongsToTenant;
    use HasFactory;

    public const ORIGIN_MANUAL = 'manual';

    /** Gap emerso dall'Ascolto (survey_responses.is_gap). */
    public const ORIGIN_SURVEY_GAP = 'survey_gap';

    public const ORIGIN_INTERVENTION = 'intervention';

    public const ORIGIN_TECH_CENSUS = 'tech_census';

    public const STATUS_OPEN = 'aperto';

    public const STATUS_COVERED = 'coperto';

    public const STATUS_ARCHIVED = 'archiviato';

    protected $fillable = [
        'tenant_id',
        'client_id',
        'category',
        'title',
        'description',
        'origin',
        'origin_type',
        'origin_id',
        'priority',
        'status',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'category' => NeedCategory::class,
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsToMany<GrantOpportunity, $this> */
    public function opportunities(): BelongsToMany
    {
        return $this->belongsToMany(
            GrantOpportunity::class,
            'grant_opportunity_needs',
            'client_need_id',
            'grant_opportunity_id'
        )->withTimestamps();
    }

    public function originLabel(): string
    {
        return match ($this->origin) {
            self::ORIGIN_SURVEY_GAP => 'gap emerso dall\'Ascolto',
            self::ORIGIN_INTERVENTION => 'intervento generato',
            self::ORIGIN_TECH_CENSUS => 'censimento tecnologico',
            default => 'inserito a mano',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function priorityOptions(): array
    {
        return [
            'alta' => 'Alta',
            'media' => 'Media',
            'bassa' => 'Bassa',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_OPEN => 'Aperto',
            self::STATUS_COVERED => 'Coperto da una pratica',
            self::STATUS_ARCHIVED => 'Archiviato',
        ];
    }

    /**
     * Peso nel punteggio del matcher.
     *
     * Un bisogno prioritario conta piu' di uno marginale: altrimenti un
     * bando che copre tre bisogni secondari batterebbe quello che risolve
     * l'unico problema urgente.
     */
    public function weight(): float
    {
        return match ($this->priority) {
            'alta' => 3.0,
            'bassa' => 1.0,
            default => 2.0,
        };
    }

    /**
     * @param  Builder<ClientNeed>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->where('status', self::STATUS_OPEN);
    }
}
