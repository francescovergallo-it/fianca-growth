<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una partecipazione: la società A possiede una quota della società B.
 *
 * È il presupposto del dimensionamento d'impresa aggregato. Senza questa
 * tabella le imprese associate e collegate non si possono nemmeno registrare,
 * quindi il calcolo non è rimandato: è impossibile.
 *
 * Quello che questo modello NON decide
 * ------------------------------------
 * Se la partecipazione renda l'impresa *autonoma*, *associata* o *collegata*.
 * Le soglie (<25%, 25-50%, >50%) sono [DA VALIDARE] e la classificazione non
 * dipende solo dalla percentuale: esistono controllo di fatto, patti
 * parasociali, diritti di voto diversi dalle quote. `relation_type` esiste ma
 * lo scrive una persona.
 *
 * La riga non collegata
 * ---------------------
 * `participated_client_id` è nullable. La nota integrativa dà nome e quota;
 * per il calcolo aggregato servono i bilanci della partecipata, cioè
 * anagrafarla e leggerne la visura — e non succede nello stesso momento. Una
 * riga non collegata **documenta il legame ma non alimenta nessun calcolo**, e
 * questa differenza va detta in pagina: una partecipazione registrata fa
 * credere che se ne sia tenuto conto.
 *
 * @property int $id
 * @property int $owner_client_id
 * @property int|null $participated_client_id
 * @property string $participated_name
 * @property string $direction
 * @property float $ownership_percent
 * @property float|null $voting_percent
 * @property bool $is_public_entity
 * @property string|null $investor_exception
 * @property string|null $relation_type
 * @property bool|null $has_control
 */
class ClientParticipation extends Model
{
    use BelongsToTenant;

    public const SOURCE_MANUAL = 'manuale';

    /** Tipicamente dalla nota integrativa, sezione partecipate. */
    public const SOURCE_BALANCE_SHEET = 'bilancio';

    public const SOURCE_VISURA = 'visura';

    public const SOURCE_AI = 'ai';

    /**
     * Le classificazioni ammesse, scritte da una persona.
     *
     * @var array<string, string>
     */
    public const RELATION_TYPES = [
        'autonoma' => 'Autonoma',
        'associata' => 'Associata',
        'collegata' => 'Collegata',
    ];

    /** Il nostro cliente possiede l'altra impresa. */
    public const DIRECTION_OUT = 'out';

    /** L'altra impresa possiede il nostro cliente. */
    public const DIRECTION_IN = 'in';

    /**
     * Gli investitori che fino al 50% NON rendono associata l'impresa.
     *
     * Allegato I Reg. (UE) 651/2014 art. 3 par. 2, secondo comma. Quale
     * eccezione si applica va scritto e non dedotto: i limiti sono diversi
     * (il business angel ha un tetto di 1.250.000 euro) e fra un anno nessuno
     * ricorda perché quel 30% non contava.
     *
     * @var array<string, string>
     */
    public const INVESTOR_EXCEPTIONS = [
        'societa_pubblica_partecipazione' => 'Società pubblica di partecipazione',
        'venture_capital' => 'Società di venture capital',
        'business_angel' => 'Business angel (entro 1.250.000 €)',
        'universita_ricerca' => 'Università o centro di ricerca senza scopo di lucro',
        'investitore_istituzionale' => 'Investitore istituzionale',
        'ente_locale_piccolo' => 'Ente locale con bilancio sotto 10 mln e meno di 5.000 abitanti',
    ];

    protected $fillable = [
        'tenant_id',
        'owner_client_id',
        'direction',
        'voting_percent',
        'is_public_entity',
        'investor_exception',
        'participated_client_id',
        'participated_name',
        'participated_vat_number',
        'ownership_percent',
        'relation_type',
        'has_control',
        'source',
        'source_document_id',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'ownership_percent' => 'float',
            'voting_percent' => 'float',
            'has_control' => 'boolean',
            'is_public_entity' => 'boolean',
        ];
    }

    /**
     * La percentuale che conta: la più alta fra capitale e diritti di voto.
     *
     * Allegato I Reg. (UE) 651/2014 art. 3 par. 2: non coincidono, e una quota
     * del 20% con voto maggiorato può dare il controllo. Guardando il solo
     * capitale quel caso risulterebbe «ininfluente».
     *
     * I voti nulli NON si assumono uguali alle quote: si usa il capitale e la
     * pagina dice che i voti non sono dichiarati. Assumerli avrebbe prodotto
     * una classificazione che sembra verificata.
     */
    public function effectivePercent(): float
    {
        return max(
            (float) $this->ownership_percent,
            (float) ($this->voting_percent ?? 0)
        );
    }

    public function isIncoming(): bool
    {
        return $this->direction === self::DIRECTION_IN;
    }

    /**
     * L'investitore è fra quelli che non fanno scattare l'associazione?
     */
    public function isExcludedInvestor(): bool
    {
        return $this->investor_exception !== null
            && array_key_exists($this->investor_exception, self::INVESTOR_EXCEPTIONS);
    }

    public function investorExceptionLabel(): ?string
    {
        return $this->investor_exception === null
            ? null
            : (self::INVESTOR_EXCEPTIONS[$this->investor_exception] ?? $this->investor_exception);
    }

    /**
     * Il tenant si deriva dalla partecipante: `owner_client_id` non è fra le
     * colonne che il trait sa risalire da sé.
     */
    protected static function booted(): void
    {
        static::creating(function (self $participation): void {
            if (blank($participation->tenant_id) && filled($participation->owner_client_id)) {
                $tenant = Client::withoutTenancy()
                    ->whereKey($participation->owner_client_id)
                    ->value('tenant_id');

                if (filled($tenant)) {
                    $participation->tenant_id = (string) $tenant;
                }
            }
        });
    }

    /** @return BelongsTo<Client, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'owner_client_id');
    }

    /** @return BelongsTo<Client, $this> */
    public function participated(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'participated_client_id');
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function sourceDocument(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'source_document_id');
    }

    /**
     * La partecipata è anagrafata, quindi i suoi dati sono recuperabili.
     *
     * È la differenza fra «lo sappiamo» e «lo possiamo calcolare».
     */
    public function isLinked(): bool
    {
        return $this->participated_client_id !== null;
    }

    /**
     * Partecipazioni che non alimentano alcun calcolo aggregato.
     */
    #[Scope]
    protected function unlinked(Builder $query): void
    {
        $query->whereNull('participated_client_id');
    }

    public function relationLabel(): ?string
    {
        return self::RELATION_TYPES[$this->relation_type] ?? null;
    }
}
