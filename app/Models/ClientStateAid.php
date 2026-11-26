<?php

namespace App\Models;

use App\Enums\AidScheme;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un aiuto di Stato ricevuto dall'azienda.
 *
 * Il registro non è una comodità contabile: è ciò che permette di sapere se
 * una nuova pratica in de minimis sfonda il plafond. Senza, lo si scopre dal
 * provvedimento di revoca, quando i soldi sono già stati spesi.
 *
 * `grant_application_id` collega l'aiuto a una nostra pratica quando c'è;
 * resta nullo per gli aiuti ottenuti altrove, che il cliente dichiara o che
 * si leggono dal Registro Nazionale Aiuti.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $client_id
 * @property int|null $grant_application_id
 * @property string $authority
 * @property string $measure_name
 * @property AidScheme $aid_scheme
 * @property string $de_minimis_sector
 * @property Carbon $granted_at
 * @property float $amount
 * @property string $source
 * @property string|null $rna_reference
 * @property string|null $notes
 */
class ClientStateAid extends Model
{
    use BelongsToTenant;
    use HasFactory;

    public const SOURCE_MANUAL = 'manual';

    /** Letto dal Registro Nazionale Aiuti. */
    public const SOURCE_RNA = 'rna';

    /**
     * Registrato da se' alla concessione di una nostra pratica.
     *
     * Fonte distinta perche' l'origine cambia cosa si puo' fare con la riga:
     * quella di una pratica si aggiorna e si rimuove da se' seguendo lo stato
     * della pratica, e modificarla a mano verrebbe sovrascritto. Le righe
     * dichiarate o lette dal RNA invece le mantiene una persona.
     */
    public const SOURCE_APPLICATION = 'application';

    protected $fillable = [
        'tenant_id',
        'client_id',
        'grant_application_id',
        'authority',
        'measure_name',
        'aid_scheme',
        'de_minimis_sector',
        'granted_at',
        'amount',
        'source',
        'rna_reference',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'aid_scheme' => AidScheme::class,
            'granted_at' => 'date',
            'amount' => 'float',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /**
     * Settori de minimis, con massimali distinti.
     *
     * Sommare agricoltura e generale su un unico plafond darebbe un residuo
     * sbagliato: i massimali sono diversi di un ordine di grandezza.
     *
     * @return array<string, string>
     */
    public static function sectorOptions(): array
    {
        return [
            'general' => 'Generale',
            'agriculture' => 'Agricoltura primaria',
            'fishery' => 'Pesca e acquacoltura',
            'sgei' => 'SIEG (servizi di interesse economico generale)',
        ];
    }

    public function sectorLabel(): string
    {
        return self::sectorOptions()[$this->de_minimis_sector] ?? $this->de_minimis_sector;
    }

    /**
     * Gli aiuti che consumano il plafond de minimis.
     *
     * @param  Builder<ClientStateAid>  $query
     */
    #[Scope]
    protected function deMinimis(Builder $query): void
    {
        $query->where('aid_scheme', AidScheme::DeMinimis->value);
    }

    /**
     * Aiuti concessi nel periodo mobile che precede una data.
     *
     * Il periodo è mobile: si guardano gli ultimi N mesi a partire dalla data
     * di riferimento, non gli anni di calendario. Usare gli anni di
     * calendario darebbe un residuo diverso a gennaio e a dicembre.
     *
     * @param  Builder<ClientStateAid>  $query
     */
    #[Scope]
    protected function inRollingPeriod(Builder $query, int $months, ?Carbon $reference = null): void
    {
        $reference ??= Carbon::today();

        /*
         * `whereDate` e non `whereBetween` su stringhe.
         *
         * La colonna e' di tipo data ma Laravel vi scrive
         * «2026-11-18 00:00:00»: confrontata come stringa con «2026-11-18»
         * risulta MAGGIORE, quindi un aiuto concesso OGGI restava fuori dal
         * periodo e non consumava il plafond. Compariva il giorno dopo.
         *
         * Per una verifica che si fa poco prima di presentare una domanda,
         * oggi e' esattamente il giorno sbagliato in cui essere in errore.
         */
        $this->grantedBetween($query, $reference->copy()->subMonths($months), $reference);
    }

    /**
     * Aiuti concessi in una finestra qualsiasi.
     *
     * Esiste perche' il periodo non e' sempre un numero di mesi: per la pesca
     * sono tre esercizi finanziari dell'impresa, e la finestra la calcola chi
     * conosce la data di chiusura del bilancio.
     *
     * `whereDate` per lo stesso motivo di `inRollingPeriod`: la colonna e' una
     * data ma Laravel vi scrive l'ora, e il confronto come stringa lascerebbe
     * fuori l'aiuto concesso nel giorno di chiusura della finestra.
     */
    #[Scope]
    protected function grantedBetween(Builder $query, Carbon $from, Carbon $to): void
    {
        $query->whereDate('granted_at', '>=', $from->toDateString())
            ->whereDate('granted_at', '<=', $to->toDateString());
    }
}
