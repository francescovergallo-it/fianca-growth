<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\SyncsDriveCopies;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Documento nell'archivio di un'azienda.
 *
 * Archivio UNICO per cliente, non per pratica: è questo che permette a un
 * cliente con cinque bandi aperti di caricare la visura una volta sola.
 *
 * Il file sta sul disco privato. Il percorso non è mai esposto al frontend: si
 * scarica solo attraverso il controller che verifica la policy e registra
 * l'accesso.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $client_id
 * @property int $document_type_id
 * @property string $title
 * @property int|null $reference_year
 * @property Carbon|null $document_date
 * @property Carbon|null $expires_at
 * @property int $version
 * @property int|null $supersedes_id
 * @property bool $is_current
 * @property string $disk
 * @property string $path
 * @property string $original_filename
 * @property string|null $mime_type
 * @property int|null $size_bytes
 * @property string|null $file_hash
 * @property string $source
 * @property int|null $uploaded_by
 * @property string $verification_status
 * @property string|null $verification_note
 * @property int|null $verified_by
 * @property Carbon|null $verified_at
 * @property string $scan_status
 * @property string|null $scan_result
 * @property string|null $google_drive_file_id
 * @property string|null $google_drive_file_url
 * @property string|null $notes
 * @property-read Client|null $client
 * @property-read DocumentType|null $documentType
 * @property-read DriveCopy|null $driveCopy
 */
class ClientDocument extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use SoftDeletes;
    use SyncsDriveCopies;

    /** In attesa di controllo da parte dello staff. */
    public const VERIFICATION_PENDING = 'da_verificare';

    /** Controllato e utilizzabile sulle pratiche. */
    public const VERIFICATION_VERIFIED = 'verificato';

    /** Rifiutato: il motivo in verification_note è ciò che legge il cliente. */
    public const VERIFICATION_REJECTED = 'rifiutato';

    public const SOURCE_STAFF = 'staff_upload';

    public const SOURCE_CLIENT = 'client_upload';

    public const SOURCE_DRIVE = 'drive_import';

    /*
     * Caricato dal fornitore con il link monouso della liberatoria.
     *
     * Il fornitore non ha un utente: `uploaded_by` è chi ha generato il link,
     * e questa origine dice che il file non l'ha caricato lui.
     */
    public const SOURCE_SUPPLIER_LINK = 'supplier_link';

    /*
     * Un modulo generato dalla piattaforma con timbro e firma del cliente.
     *
     * Resta FUORI dall'archivio dell'impresa: dentro c'è l'immagine del
     * timbro, e da un PDF un'immagine si estrae. Dopo il caricamento il
     * cliente non deve poter rivedere né scaricare i suoi dati di firma.
     */
    public const SOURCE_SIGNED_MODULE = 'signed_module';

    public const SCAN_NOT_RUN = 'non_eseguita';

    public const SCAN_CLEAN = 'pulito';

    public const SCAN_INFECTED = 'infetto';

    public const SCAN_FAILED = 'non_riuscita';

    public const REJECTED_WITHOUT_REASON = 'Il file ricevuto non va bene. Scriveteci e vi diciamo che cosa serve.';

    protected $fillable = [
        'tenant_id',
        'client_id',
        'document_type_id',
        'title',
        'reference_year',
        'document_date',
        'expires_at',
        'version',
        'supersedes_id',
        'is_current',
        'disk',
        'path',
        'original_filename',
        'mime_type',
        'size_bytes',
        'file_hash',
        'source',

        // L'import da cui viene il documento, se viene da un import: serve ad
        // annullarlo senza cercare le note per testo.
        'import_batch_id',
        'uploaded_by',
        'verification_status',
        'verification_note',
        'verified_by',
        'verified_at',
        'scan_status',
        'scan_result',
        'google_drive_file_id',
        'google_drive_file_url',
        'notes',
    ];

    /**
     * Il percorso sul disco non va mai serializzato verso il frontend: è
     * un'informazione che serve solo al server.
     *
     * @var list<string>
     */
    protected $hidden = ['path', 'disk'];

    protected function casts(): array
    {
        return [
            'document_date' => 'date',
            'expires_at' => 'date',
            'verified_at' => 'datetime',
            'is_current' => 'boolean',
            'reference_year' => 'integer',
            'version' => 'integer',
            'size_bytes' => 'integer',
        ];
    }

    /**
     * La copia su Drive. Non esce mai verso il cliente.
     *
     * @return MorphOne<DriveCopy, $this>
     */
    public function driveCopy(): MorphOne
    {
        return $this->morphOne(DriveCopy::class, 'source');
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<DocumentType, $this> */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** @return BelongsTo<User, $this> */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function isVerified(): bool
    {
        return $this->verification_status === self::VERIFICATION_VERIFIED;
    }

    public function isRejected(): bool
    {
        return $this->verification_status === self::VERIFICATION_REJECTED;
    }

    /** Il motivo del rifiuto, scritto per il cliente. Su un documento verificato la nota è interna. */
    public function rejectionReason(): ?string
    {
        if (! $this->isRejected()) {
            return null;
        }

        return filled($this->verification_note) ? $this->verification_note : self::REJECTED_WITHOUT_REASON;
    }

    public static function expiredReason(?Carbon $until): string
    {
        return $until === null
            ? 'Non è più valido: ce ne serve uno aggiornato.'
            : 'Era valido fino al '.$until->format('d/m/Y').': ce ne serve uno aggiornato.';
    }

    /**
     * Scaduto.
     *
     * Un documento senza `expires_at` NON è scaduto: è un documento che non
     * scade. Trattare null come scaduto renderebbe metà dell'archivio
     * perennemente da rifare.
     */
    public function isExpired(?Carbon $at = null): bool
    {
        if ($this->expires_at === null) {
            return false;
        }

        return $this->expires_at->lessThan($at ?? Carbon::today());
    }

    /**
     * Fino a quando vale, se chi lo chiede lo vuole più recente del solito.
     *
     * Vince la data più vicina: un bando può essere più severo, mai allungare
     * la scadenza di un documento.
     */
    public function validUntil(?int $maxAgeDays = null): ?Carbon
    {
        $limit = $maxAgeDays === null ? null : $this->document_date?->copy()->addDays($maxAgeDays);

        return match (true) {
            $limit === null => $this->expires_at,
            $this->expires_at === null => $limit,
            default => $this->expires_at->min($limit),
        };
    }

    /**
     * La data che manca per sapere quando scade: senza, varrebbe per sempre.
     *
     * Capita ai file arrivati da una cartella: nessuno l'ha scritta.
     */
    public function missingDate(): ?string
    {
        $needed = $this->documentType?->dateNeeded();

        return match ($needed) {
            'document_date' => $this->document_date === null && $this->expires_at === null ? $needed : null,
            // Chi carica a mano può aver detto che non scade; una cartella no.
            'expires_at' => $this->expires_at === null && $this->source === self::SOURCE_DRIVE && ! $this->isVerified() ? $needed : null,
            default => null,
        };
    }

    /**
     * Utilizzabile su una pratica: verificato, non scaduto, non infetto.
     */
    public function isUsable(?Carbon $at = null): bool
    {
        return $this->isVerified()
            && ! $this->isExpired($at)
            && $this->scan_status !== self::SCAN_INFECTED;
    }

    /**
     * Giorni che restano alla scadenza. Negativo se già scaduto, null se il
     * documento non scade.
     */
    public function daysToExpiry(?Carbon $at = null): ?int
    {
        if ($this->expires_at === null) {
            return null;
        }

        return (int) ($at ?? Carbon::today())->startOfDay()
            ->diffInDays($this->expires_at->copy()->startOfDay(), false);
    }

    /**
     * @return array<string, string>
     */
    public static function verificationOptions(): array
    {
        return [
            self::VERIFICATION_PENDING => 'Da verificare',
            self::VERIFICATION_VERIFIED => 'Verificato',
            self::VERIFICATION_REJECTED => 'Rifiutato',
        ];
    }

    /**
     * Solo la versione corrente: le precedenti si conservano ma non si
     * propongono.
     *
     * @param  Builder<ClientDocument>  $query
     */
    #[Scope]
    protected function current(Builder $query): void
    {
        $query->where('is_current', true);
    }

    /**
     * Documenti che si possono collegare a una pratica.
     *
     * @param  Builder<ClientDocument>  $query
     */
    #[Scope]
    protected function usable(Builder $query): void
    {
        $query->where('is_current', true)
            ->where('verification_status', self::VERIFICATION_VERIFIED)
            ->where('scan_status', '!=', self::SCAN_INFECTED)
            ->where(function (Builder $inner): void {
                $inner->whereNull('expires_at')
                    ->orWhere('expires_at', '>=', Carbon::today()->toDateString());
            });
    }

    /**
     * @param  Builder<ClientDocument>  $query
     */
    #[Scope]
    protected function expiringWithin(Builder $query, int $days): void
    {
        $query->where('is_current', true)
            ->whereNotNull('expires_at')
            ->whereBetween('expires_at', [
                Carbon::today()->toDateString(),
                Carbon::today()->addDays($days)->toDateString(),
            ]);
    }
}
