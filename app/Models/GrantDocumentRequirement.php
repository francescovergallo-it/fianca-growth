<?php

namespace App\Models;

use App\Enums\GrantPhase;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Documento richiesto da un bando in una certa fase.
 *
 * `scope` distingue i documenti dell'azienda, riusabili dall'archivio (visura,
 * bilancio, statuto), da quelli della singola pratica. È questa colonna che
 * permette a un cliente con cinque bandi aperti di caricare la visura una
 * volta sola.
 *
 * @property int $id
 * @property int $grant_program_id
 * @property int $document_type_id
 * @property GrantPhase $phase
 * @property bool $is_mandatory
 * @property string $scope
 * @property int|null $max_age_days
 * @property string|null $client_instructions
 * @property string|null $internal_notes
 * @property bool $needs_review
 * @property string|null $template_path
 * @property string|null $template_url
 * @property int $sort_order
 * @property bool $is_active
 * @property-read GrantProgram|null $program
 * @property-read DocumentType|null $documentType
 */
class GrantDocumentRequirement extends Model
{
    /** Documento dell'azienda: si cerca in archivio prima di chiederlo. */
    public const SCOPE_BASE = 'base';

    /** Documento che vale solo per questa pratica. */
    public const SCOPE_SPECIFIC = 'specific';

    use HasFactory;

    protected $fillable = [
        'grant_program_id',
        'document_type_id',
        'phase',
        'is_mandatory',

        // Richiesto solo sopra questa soglia d'investimento (DA VALIDARE
        // sull'Avviso). Nullo = sempre richiesto.
        'min_investment_amount',
        // Il documento dev'essere più recente di tanti giorni. Nullo = basta la validità solita.
        'max_age_days',
        'scope',
        'client_instructions',

        // Solo per lo studio: non va mai nelle risorse dell'Area Cliente.
        'internal_notes',

        // La fase non era certa quando i bandi sono stati convertiti.
        'needs_review',
        'template_path',
        'template_url',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'phase' => GrantPhase::class,
            'is_mandatory' => 'boolean',
            'needs_review' => 'boolean',
            'min_investment_amount' => 'decimal:2',
            'max_age_days' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    /** @return BelongsTo<DocumentType, $this> */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    public function isReusableFromArchive(): bool
    {
        /*
         * Le dichiarazioni valide per la singola domanda non si riusano.
         *
         * Sono documenti aziendali a tutti gli effetti - stesso cliente,
         * stesso contenuto - e per questo finivano riusati dall'archivio e
         * marcati «verificato». Ma la dichiarazione di dimensione d'impresa e
         * quella de minimis si riferiscono a UNA domanda: riusare quella
         * dell'anno scorso non è allegare un documento vecchio, è allegare una
         * dichiarazione che dice il falso. E nessuno se ne accorge, perché il
         * requisito risulta soddisfatto.
         */
        if ($this->documentType?->isPerApplication() === true) {
            return false;
        }

        return $this->scope === self::SCOPE_BASE;
    }

    /**
     * Il gruppo segue il tipo di documento: nessuno lo sceglie riga per riga.
     */
    public static function scopeFor(?DocumentType $type): string
    {
        return $type?->is_base_document === true ? self::SCOPE_BASE : self::SCOPE_SPECIFIC;
    }

    /**
     * @return array<string, string>
     */
    public static function scopeOptions(): array
    {
        return [
            self::SCOPE_BASE => 'Documento aziendale (riusabile)',
            self::SCOPE_SPECIFIC => 'Specifico della pratica',
        ];
    }

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    #[Scope]
    protected function mandatory(Builder $query): void
    {
        $query->where('is_mandatory', true);
    }
}
