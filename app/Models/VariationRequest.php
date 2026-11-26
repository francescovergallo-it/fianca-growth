<?php

namespace App\Models;

use App\Enums\VariationRequestStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una richiesta di variazione al piano investimenti.
 *
 * **Prima dell'approvazione non modifica nulla.** Una richiesta che cambiasse
 * il piano in attesa di risposta darebbe un piano che non è né quello
 * presentato né quello approvato: in istruttoria non si saprebbe più quale si
 * sta rendicontando, e il confronto fra progetto e documenti perderebbe il suo
 * riferimento.
 *
 * Quando è approvata genera una **nuova versione** del piano, e la versione
 * resta legata alla richiesta: senza quel legame, fra un anno nessuno sa
 * perché il piano è cambiato.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_application_id
 * @property string $type
 * @property string $description
 * @property string|null $reason
 * @property int|null $from_investment_plan_item_id
 * @property int|null $to_grant_expense_category_id
 * @property int|null $to_expense_taxonomy_subcategory_id
 * @property float|null $amount
 * @property VariationRequestStatus $status
 * @property string $origin
 * @property int|null $resulting_plan_version_id
 * @property Carbon|null $submitted_at
 * @property Carbon|null $answered_at
 */
class VariationRequest extends Model
{
    use BelongsToTenant;

    public const TYPE_CAMBIO_BENE = 'cambio_bene';

    public const TYPE_CAMBIO_CATEGORIA = 'cambio_categoria';

    public const TYPE_CAMBIO_FORNITORE = 'cambio_fornitore';

    public const TYPE_CRONOPROGRAMMA = 'cronoprogramma';

    public const TYPE_ALTRO = 'altro';

    /** @var array<string, string> */
    public const TYPES = [
        self::TYPE_CAMBIO_BENE => 'Cambio di bene',
        self::TYPE_CAMBIO_CATEGORIA => 'Spostamento fra categorie',
        self::TYPE_CAMBIO_FORNITORE => 'Cambio di fornitore',
        self::TYPE_CRONOPROGRAMMA => 'Cronoprogramma',
        self::TYPE_ALTRO => 'Altro',
    ];

    /** Nata nello studio. */
    public const ORIGIN_STUDIO = 'studio';

    /** Proposta dall'azienda dall'Area Cliente: è una domanda, non una decisione. */
    public const ORIGIN_CLIENTE = 'cliente';

    protected $fillable = [
        'tenant_id',
        'grant_application_id',
        'type',
        'description',
        'reason',
        'from_investment_plan_item_id',
        'to_grant_expense_category_id',
        'to_expense_taxonomy_subcategory_id',
        'amount',
        'status',
        'submitted_at',
        'answered_at',
        'answer_note',
        'request_document_id',
        'answer_document_id',
        'resulting_plan_version_id',
        'origin',
        'created_by',
        'decided_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'status' => VariationRequestStatus::class,
            'submitted_at' => 'date',
            'answered_at' => 'date',
        ];
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /** @return BelongsTo<InvestmentPlanItem, $this> */
    public function fromItem(): BelongsTo
    {
        return $this->belongsTo(InvestmentPlanItem::class, 'from_investment_plan_item_id');
    }

    /** @return BelongsTo<GrantExpenseCategory, $this> */
    public function toCategory(): BelongsTo
    {
        return $this->belongsTo(GrantExpenseCategory::class, 'to_grant_expense_category_id');
    }

    /** @return BelongsTo<ExpenseTaxonomySubcategory, $this> */
    public function toSubcategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseTaxonomySubcategory::class, 'to_expense_taxonomy_subcategory_id');
    }

    /**
     * Chi l'ha scritta.
     *
     * Serve all'approvazione: la nuova versione del piano ha bisogno di un
     * autore, e una versione senza autore non si puo' ricondurre a nessuna
     * decisione.
     *
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<InvestmentPlanVersion, $this> */
    public function resultingVersion(): BelongsTo
    {
        return $this->belongsTo(InvestmentPlanVersion::class, 'resulting_plan_version_id');
    }

    #[Scope]
    protected function openRequests(Builder $query): void
    {
        $query->whereNotIn('status', [
            VariationRequestStatus::Approvata->value,
            VariationRequestStatus::Respinta->value,
        ]);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function isFromClient(): bool
    {
        return $this->origin === self::ORIGIN_CLIENTE;
    }

    /**
     * Sposta importi fra capitoli diversi?
     *
     * È sempre una modifica rigida, in qualunque tipo di bando: anche dove le
     * variazioni dentro la categoria sono libere, cambiare la ripartizione fra
     * categorie cambia le quote su cui l'ente ha deliberato.
     */
    public function movesBetweenCategories(): bool
    {
        if ($this->to_grant_expense_category_id === null) {
            return false;
        }

        $origine = $this->fromItem?->grant_expense_category_id;

        return $origine !== null
            && (int) $origine !== (int) $this->to_grant_expense_category_id;
    }
}
