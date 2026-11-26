<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * La liberatoria del fornitore: la dichiarazione che il pagamento è arrivato.
 *
 * Due documenti, non uno
 * ----------------------
 * `facsimile_document_id` è il modello precompilato che **mandiamo noi**;
 * `signed_document_id` è la liberatoria firmata che **torna dal fornitore**.
 * Confonderli farebbe risultare «ricevuta» una liberatoria di cui esiste solo
 * il modello che abbiamo spedito — e il dossier risulterebbe completo con un
 * documento scritto da noi.
 *
 * Il link monouso
 * ---------------
 * Il fornitore non è un utente della piattaforma e non deve diventarlo. Il
 * token apre **una sola pagina** — quel caricamento — e si chiude al primo uso:
 * un link che resta valido dopo l'uso gira nelle email del fornitore per mesi.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $procurement_id
 * @property int|null $supplier_id
 * @property string $status
 * @property int|null $facsimile_document_id
 * @property int|null $signed_document_id
 * @property string|null $upload_token
 * @property Carbon|null $upload_token_expires_at
 * @property Carbon|null $upload_token_used_at
 * @property Carbon|null $sent_at
 * @property Carbon|null $received_at
 */
class SupplierRelease extends Model
{
    use BelongsToTenant;

    public const STATUS_REQUESTED = 'richiesta';

    public const STATUS_SENT = 'inviata';

    public const STATUS_RECEIVED = 'ricevuta';

    public const STATUS_VERIFIED = 'verificata';

    public const STATUS_REJECTED = 'rifiutata';

    /** @var array<string, string> */
    public const STATUSES = [
        self::STATUS_REQUESTED => 'Da richiedere',
        self::STATUS_SENT => 'Richiesta al fornitore',
        self::STATUS_RECEIVED => 'Ricevuta, da verificare',
        self::STATUS_VERIFIED => 'Verificata',
        self::STATUS_REJECTED => 'Rifiutata',
    ];

    protected $fillable = [
        'tenant_id',
        'procurement_id',
        'supplier_id',
        'status',
        'facsimile_document_id',
        'signed_document_id',
        'sent_to_email',
        'sent_at',
        'received_at',
        'upload_token',
        'upload_token_expires_at',
        'upload_token_used_at',
        'notes',
        'created_by',
        'verified_by',
        'verified_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => self::STATUS_REQUESTED,
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'received_at' => 'datetime',
            'upload_token_expires_at' => 'datetime',
            'upload_token_used_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Procurement, $this> */
    public function procurement(): BelongsTo
    {
        return $this->belongsTo(Procurement::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function signedDocument(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'signed_document_id');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /**
     * Il link di caricamento è ancora valido?
     *
     * Tre condizioni, e ognuna chiude il link per un motivo diverso: non
     * esiste, è stato usato, è scaduto. Metterle insieme in un solo booleano
     * va bene per decidere; per spiegarlo a chi ci clicca servono i tre casi,
     * e `tokenProblem()` li distingue.
     */
    public function tokenIsValid(?Carbon $riferimento = null): bool
    {
        return $this->tokenProblem($riferimento) === null;
    }

    /**
     * Perché il link non funziona, se non funziona.
     *
     * Il fornitore che ci clicca non ha nessun modo di capirlo da sé: «pagina
     * non trovata» lo manda a scrivere all'impresa, che scrive allo studio,
     * che rigenera il link. Dirlo risparmia due passaggi.
     */
    public function tokenProblem(?Carbon $riferimento = null): ?string
    {
        $riferimento ??= Carbon::now();

        if (blank($this->upload_token)) {
            return 'Per questa liberatoria non è stato generato nessun link di caricamento.';
        }

        if ($this->upload_token_used_at !== null) {
            return 'Questo link è già stato usato: la liberatoria è stata caricata il '
                .$this->upload_token_used_at->format('d/m/Y').'. Se serve caricarne un\'altra, '
                .'va chiesto un link nuovo.';
        }

        if ($this->upload_token_expires_at !== null
            && $this->upload_token_expires_at->lessThan($riferimento)) {
            return 'Questo link è scaduto il '
                .$this->upload_token_expires_at->format('d/m/Y')
                .'. Va chiesto un link nuovo.';
        }

        return null;
    }

    public function isSettled(): bool
    {
        return $this->status === self::STATUS_VERIFIED;
    }

    /**
     * Il tenant si deriva dall'acquisto.
     */
    protected static function booted(): void
    {
        static::creating(function (self $riga): void {
            if (blank($riga->tenant_id) && filled($riga->procurement_id)) {
                $tenant = Procurement::withoutTenancy()
                    ->whereKey($riga->procurement_id)
                    ->value('tenant_id');

                if (filled($tenant)) {
                    $riga->tenant_id = (string) $tenant;
                }
            }
        });
    }
}
