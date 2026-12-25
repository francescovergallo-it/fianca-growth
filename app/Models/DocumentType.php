<?php

namespace App\Models;

use App\Services\Documents\DocumentValidity;
use App\Services\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Tipo di documento (visura, bilancio, DURC, statuto, preventivo…).
 *
 * È una tabella e non un enum perché i bandi chiedono documenti che non si
 * possono prevedere, e l'operatore deve poterne aggiungere uno senza aspettare
 * un rilascio.
 *
 * Comune a tutti gli studi (`'*'`), o aggiunto da uno solo. Non usa
 * `BelongsToTenant`: quel filtro nasconderebbe i tipi comuni.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property int|null $default_validity_days
 * @property string $expiry_source
 * @property bool $is_base_document
 * @property bool $requires_year
 * @property int $sort_order
 * @property bool $is_active
 */
class DocumentType extends Model
{
    use HasFactory;

    /** I tipi comuni a tutti gli studi, come in `NormativeReference`. */
    public const PLATFORM = '*';

    /** Scade N giorni dopo la data del documento: visura, DURC. */
    public const EXPIRY_FIXED_DAYS = 'fixed_days';

    /**
     * La scadenza è scritta sul documento stesso.
     *
     * Il titolo di disponibilità della sede scade con il contratto; il
     * documento d'identità alla data che ha stampata sopra. Nessuna formula
     * la può dedurre dalla data di emissione: va letta e trascritta, e il
     * sistema deve chiederla invece di considerare il documento eterno.
     */
    public const EXPIRY_ON_DOCUMENT = 'on_document';

    /**
     * Vale per una domanda sola.
     *
     * Le dichiarazioni di dimensione d'impresa e de minimis non scadono nel
     * tempo: si riferiscono a una domanda specifica. Riusare quella dell'anno
     * scorso non è usare un documento vecchio, è allegare una dichiarazione
     * che dice il falso.
     */
    public const EXPIRY_PER_APPLICATION = 'per_application';

    /** Statuto, atto costitutivo: non scadono. */
    public const EXPIRY_NONE = 'none';

    /**
     * @var array<string, string>
     */
    public const EXPIRY_SOURCES = [
        self::EXPIRY_FIXED_DAYS => 'Giorni dalla data del documento',
        self::EXPIRY_ON_DOCUMENT => 'Data scritta sul documento',
        self::EXPIRY_PER_APPLICATION => 'Valido per la singola domanda',
        self::EXPIRY_NONE => 'Non scade',
    ];

    /**
     * Documenti che non escono da Growth.
     *
     * Sul Drive li aprirebbe chiunque ne sia membro, senza i permessi per
     * cliente e senza il registro dei download.
     *
     * @var array<int, string>
     */
    public const RESERVED_CODES = [
        'documento_identita_legale_rappresentante', 'centrale_rischi', 'estratto_conto',
    ];

    /**
     * Documenti che nascono con la spesa: prima della concessione non esistono.
     *
     * @var array<int, string>
     */
    public const SPENDING_CODES = [
        'fattura', 'fattura_accompagnatoria', 'quietanza', 'ddt', 'contabile_bonifico', 'liberatoria_fornitore',
    ];

    protected $fillable = [
        'tenant_id',
        'code',
        'name',
        'description',
        'default_validity_days',
        'expiry_source',
        'is_base_document',
        'requires_year',
        'is_versioned',
        'sort_order',
        'is_active',
    ];

    /**
     * Il default della colonna, visibile anche subito dopo `create()`.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'tenant_id' => self::PLATFORM,
        'is_versioned' => true,
    ];

    /**
     * I tipi che, alla creazione, si ACCUMULANO invece di sostituirsi.
     *
     * Valore di partenza per il seeder, non una regola: dopo la creazione il
     * dato sta sul tipo e si cambia lì. Un documento che si accumula è uno per
     * acquisto, per pratica o per soggetto — dieci fatture sono dieci fatture,
     * non dieci versioni della stessa.
     *
     * @var array<int, string>
     */
    public const ACCUMULATING_CODES = [
        'preventivo', 'accettazione_preventivo', 'conferma_ordine', 'fattura',
        'fattura_accompagnatoria', 'quietanza', 'ddt', 'contabile_bonifico',
        'estratto_conto', 'liberatoria_fornitore', 'contratto_leasing', 'piano_rate',
        'domanda_presentata', 'provvedimento_concessione', 'relazione_tecnico_estimativa',
        'computo_metrico', 'delibera_finanziamento', 'dichiarazione_dimensione_impresa',
        'dichiarazione_de_minimis', 'dichiarazione_requisiti', 'dichiarazione_dnsh',
        'matrice_ambientale', 'verifica_climatica',
        'perizia_giurata_collegate', 'bilancio_collegata', 'cv_consulente',
        'altro',
    ];

    /**
     * Ogni studio vede i tipi comuni e i suoi. Fuori da una richiesta (code,
     * comandi) e per il superadmin non si filtra, come per le altre tabelle.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $query): void {
            $context = app(TenantContext::class);
            $tenantId = $context->tenantId();

            if ($tenantId !== null && ! $context->bypassesScope()) {
                $query->whereIn('document_types.tenant_id', [self::PLATFORM, $tenantId]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'default_validity_days' => 'integer',
            'is_base_document' => 'boolean',
            'requires_year' => 'boolean',
            'is_versioned' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Data di scadenza calcolabile di un documento di questo tipo.
     *
     * Restituisce null quando il tipo non scade **o quando la scadenza non si
     * può calcolare**, e sono due casi diversi che portavano allo stesso
     * silenzio: il documento d'identità risultava eterno perché nessuna
     * formula sapeva dedurre la data stampata sopra. Per distinguerli ci sono
     * `expiresOnDocument()` e `isPerApplication()`, e chi salva un documento
     * deve guardarli.
     */
    public function expiryFor(?Carbon $documentDate): ?Carbon
    {
        if ($this->expirySource() !== self::EXPIRY_FIXED_DAYS) {
            return null;
        }

        $days = $this->validityDays();

        return $documentDate === null || $days === null ? null : $documentDate->copy()->addDays($days);
    }

    /**
     * I giorni di validità per lo studio corrente: i suoi, o quelli comuni.
     */
    public function validityDays(): ?int
    {
        return $this->hasEditableValidity() ? app(DocumentValidity::class)->daysFor($this) : null;
    }

    /**
     * Si può dire «vale N giorni»? Non se la data è stampata sul documento, né
     * se vale per una domanda sola.
     */
    public function hasEditableValidity(): bool
    {
        return ! in_array($this->expiry_source, [self::EXPIRY_ON_DOCUMENT, self::EXPIRY_PER_APPLICATION], true);
    }

    /**
     * Lo apre solo chi lavora sull'azienda, non chi la può soltanto vedere.
     */
    public function isReserved(): bool
    {
        return in_array($this->code, self::RESERVED_CODES, true);
    }

    /**
     * Il tipo ha una scadenza, da qualunque parte arrivi.
     */
    public function expires(): bool
    {
        return match ($this->expirySource()) {
            self::EXPIRY_FIXED_DAYS => $this->validityDays() !== null,
            self::EXPIRY_ON_DOCUMENT => true,
            default => false,
        };
    }

    /**
     * La data di scadenza va letta sul documento e trascritta a mano.
     */
    public function expiresOnDocument(): bool
    {
        return $this->expirySource() === self::EXPIRY_ON_DOCUMENT;
    }

    /**
     * Quale data chiedere a chi carica: quella del documento, la scadenza
     * scritta sopra, o nessuna.
     */
    public function dateNeeded(): ?string
    {
        return match (true) {
            ! $this->expires() => null,
            $this->expiresOnDocument() => 'expires_at',
            default => 'document_date',
        };
    }

    /**
     * Vale per una domanda sola: non si riusa da un'altra pratica.
     */
    public function isPerApplication(): bool
    {
        return $this->expirySource() === self::EXPIRY_PER_APPLICATION;
    }

    /**
     * @return array{id: int, name: string, is_base_document: bool}
     */
    public function option(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'is_base_document' => $this->is_base_document];
    }

    public function expirySourceLabel(): string
    {
        return self::EXPIRY_SOURCES[$this->expirySource()] ?? $this->expirySource();
    }

    /**
     * Il valore in colonna, con la vecchia semantica come ripiego.
     *
     * Una riga creata da codice che non conosce `expiry_source` resta
     * leggibile: con i giorni valorizzati vale `fixed_days`, senza vale
     * `none`. È lo stesso comportamento di prima della colonna, e non un
     * default che cambia di nascosto il senso del dato.
     */
    private function expirySource(): string
    {
        $valore = (string) ($this->expiry_source ?? '');

        if (! $this->hasEditableValidity()) {
            return $valore;
        }

        return $this->validityDays() === null
            ? self::EXPIRY_NONE
            : self::EXPIRY_FIXED_DAYS;
    }

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * I documenti dell'azienda, riusabili fra pratiche diverse.
     */
    #[Scope]
    protected function base(Builder $query): void
    {
        $query->where('is_base_document', true);
    }
}
