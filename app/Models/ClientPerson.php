<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una persona fisica collegata a un'azienda: amministratore, socio, legale
 * rappresentante.
 *
 * Perché i ruoli sono colonne e non righe
 * ---------------------------------------
 * La stessa persona è quasi sempre amministratore **e** socio. Con una riga
 * per ruolo il suo documento d'identità andrebbe inserito due volte, e basta
 * aggiornarne uno per ritrovarsi due scadenze diverse sulla stessa persona —
 * e la scadenza è il dato per cui questa tabella esiste.
 *
 * Le società socie non stanno qui: stanno in `client_participations`, perché
 * di una società serve la visura, non la carta d'identità.
 *
 * @property int $id
 * @property int $client_id
 * @property string $full_name
 * @property string|null $fiscal_code
 * @property bool $is_legal_representative
 * @property bool $is_administrator
 * @property bool $is_shareholder
 * @property float|null $ownership_percent
 * @property Carbon|null $identity_document_expires_at
 * @property string $source
 */
class ClientPerson extends Model
{
    use BelongsToTenant;

    /** Il dato è stato scritto da una persona. */
    public const SOURCE_MANUAL = 'manuale';

    /** Letto da una visura camerale. */
    public const SOURCE_VISURA = 'visura';

    /** Estratto dall'AI: va controllato. */
    public const SOURCE_AI = 'ai';

    /**
     * Tipi di documento d'identità ammessi.
     *
     * @var array<string, string>
     */
    /**
     * La carta d'identità CARTACEA è una voce a sé.
     *
     * Non è pignoleria: dal 03/08/2026 le cartacee hanno perso validità (Reg.
     * UE 2025/1208) e il DL 108/2026 art. 11 le lascia utilizzabili, se non
     * scadute, solo fino al 31/01/2027 per i rapporti con la PA. Una domanda
     * presentata dopo quella data con quel documento è una domanda da rifare.
     *
     * Il formato non si deduce dal numero né dalla scadenza: lo dichiara chi
     * registra la persona. Senza questa voce l'avviso non si potrebbe dare, e
     * la data passerebbe in silenzio.
     */
    public const DOCUMENT_TYPE_PAPER_ID = 'carta_identita_cartacea';

    public const DOCUMENT_TYPES = [
        'carta_identita' => 'Carta d\'identità elettronica (CIE)',
        self::DOCUMENT_TYPE_PAPER_ID => 'Carta d\'identità cartacea',
        'passaporto' => 'Passaporto',
        'patente' => 'Patente di guida',
    ];

    protected $fillable = [
        'tenant_id',
        'client_id',
        'full_name',
        'fiscal_code',
        'birth_date',
        'birth_place',
        'is_legal_representative',
        'is_administrator',
        'is_shareholder',
        'role_title',
        'appointed_at',
        'ownership_percent',
        'identity_document_type',
        'identity_document_number',
        'identity_document_expires_at',
        'identity_document_id',
        'email',
        'phone',
        'notes',
        'source',
        'source_document_id',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'appointed_at' => 'date',
            'identity_document_expires_at' => 'date',
            'is_legal_representative' => 'boolean',
            'is_administrator' => 'boolean',
            'is_shareholder' => 'boolean',
            'ownership_percent' => 'float',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function identityDocument(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'identity_document_id');
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function sourceDocument(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'source_document_id');
    }

    /**
     * Il documento d'identità è scaduto a una certa data.
     *
     * Senza scadenza registrata risponde `false`: «non lo so» non è «scaduto».
     * Il fatto che manchi è un'altra segnalazione, non questa.
     */
    /**
     * La persona è registrata con una carta d'identità cartacea.
     */
    public function usesPaperIdentityCard(): bool
    {
        return $this->identity_document_type === self::DOCUMENT_TYPE_PAPER_ID;
    }

    public function identityDocumentExpired(?Carbon $reference = null): bool
    {
        if ($this->identity_document_expires_at === null) {
            return false;
        }

        return $this->identity_document_expires_at->lt($reference ?? Carbon::today());
    }

    /**
     * Scade entro N giorni (e non è già scaduto).
     */
    public function identityDocumentExpiringWithin(int $days, ?Carbon $reference = null): bool
    {
        if ($this->identity_document_expires_at === null) {
            return false;
        }

        $reference ??= Carbon::today();

        return $this->identity_document_expires_at->gte($reference)
            && $this->identity_document_expires_at->lte($reference->copy()->addDays($days));
    }

    /**
     * Le persone il cui documento scade entro N giorni, o è già scaduto.
     *
     * `whereDate` e non un confronto fra stringhe: la colonna è una data, ma
     * il confronto diretto con un `Carbon` scriverebbe `2026-11-18 00:00:00`,
     * che paragonato a `2026-11-18` risulta maggiore — e un documento che
     * scade **oggi** resterebbe fuori proprio il giorno in cui conta.
     */
    #[Scope]
    protected function identityExpiringWithin(Builder $query, int $days, ?Carbon $reference = null): void
    {
        $reference ??= Carbon::today();

        $query->whereNotNull('identity_document_expires_at')
            ->whereDate('identity_document_expires_at', '<=', $reference->copy()->addDays($days)->toDateString());
    }

    /**
     * Chi ha bisogno del documento d'identità in una pratica.
     *
     * Amministratori, legali rappresentanti e soci: i tre ruoli che i bandi
     * chiedono di documentare.
     */
    #[Scope]
    protected function requiringIdentityDocument(Builder $query): void
    {
        $query->where(function (Builder $inner): void {
            $inner->where('is_administrator', true)
                ->orWhere('is_legal_representative', true)
                ->orWhere('is_shareholder', true);
        });
    }

    /**
     * I ruoli in una riga, per l'interfaccia.
     */
    public function rolesLabel(): string
    {
        $ruoli = [];

        if ($this->is_legal_representative) {
            $ruoli[] = 'Legale rappresentante';
        }

        if ($this->is_administrator) {
            $ruoli[] = 'Amministratore';
        }

        if ($this->is_shareholder) {
            $ruoli[] = 'Socio';
        }

        if ($ruoli === []) {
            return 'Nessun ruolo indicato';
        }

        return implode(', ', $ruoli);
    }
}
