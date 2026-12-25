<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un file in attesa, con la proposta di dove va.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $document_intake_id
 * @property string $filename
 * @property string|null $folder_path
 * @property string|null $drive_file_id
 * @property string|null $drive_stamp
 * @property string|null $disk
 * @property string|null $path
 * @property string|null $mime_type
 * @property int|null $size_bytes
 * @property string|null $file_hash
 * @property string $status
 * @property int $attempts
 * @property string|null $error
 * @property int|null $client_id
 * @property int|null $document_type_id
 * @property int|null $grant_application_document_id
 * @property Carbon|null $document_date
 * @property Carbon|null $expires_at
 * @property bool $has_no_expiry
 * @property int|null $reference_year
 * @property list<string>|null $flags
 * @property list<string>|null $reasons
 * @property string|null $ai_status
 * @property string|null $ai_service
 * @property int|null $client_document_id
 * @property int|null $handled_by
 * @property Carbon|null $handled_at
 * @property Carbon|null $updated_at
 * @property-read DocumentIntake $intake
 * @property-read Client|null $client
 * @property-read DocumentType|null $documentType
 */
class DocumentIntakeFile extends Model
{
    use BelongsToTenant;

    public const QUEUED = 'in_coda';

    public const READY = 'da_confermare';

    public const UNSURE = 'da_riconoscere';

    /** Non scaricato dal Drive: «Riprendi» ci riprova. */
    public const FAILED = 'non_scaricato';

    /** Formato o dimensione che l'archivio non accetta: non si riprova. */
    public const EXCLUDED = 'non_ammesso';

    public const CONFIRMED = 'confermato';

    public const DISCARDED = 'scartato';

    /** Aspettano una persona. */
    public const OPEN = [self::READY, self::UNSURE];

    public const FLAG_OTHER_COMPANY = 'altra_azienda';

    /** Di un'azienda che chi ha creato il lotto non segue. */
    public const FLAG_NOT_ASSIGNED = 'azienda_non_assegnata';

    public const FLAG_UNREADABLE = 'illeggibile';

    public const FLAG_TYPE_CONFLICT = 'tipo_discorde';

    /** Finché ce n'è uno, il file resta incerto. */
    public const DOUBTS = [self::FLAG_OTHER_COMPANY, self::FLAG_NOT_ASSIGNED, self::FLAG_UNREADABLE, self::FLAG_TYPE_CONFLICT];

    public const FLAG_DUPLICATE = 'doppione';

    public const FLAG_OLDER = 'versione_vecchia';

    /** Nome, cartella o testo fanno pensare a un documento riservato: mai all'AI. */
    public const FLAG_MAYBE_RESERVED = 'forse_riservato';

    /** Dal testo non si ricava niente: all'AI andrebbe intero. */
    public const FLAG_NO_TEXT = 'senza_testo';

    public const AI_QUEUED = 'in_coda';

    public const AI_RUNNING = 'in_corso';

    public const AI_DONE = 'letto';

    public const AI_FAILED = 'non_riuscito';

    protected $fillable = [
        'tenant_id', 'document_intake_id', 'filename', 'folder_path', 'drive_file_id', 'drive_stamp',
        'disk', 'path', 'mime_type', 'size_bytes', 'file_hash', 'status', 'attempts', 'error',
        'client_id', 'document_type_id', 'grant_application_document_id',
        'document_date', 'expires_at', 'has_no_expiry', 'reference_year', 'flags', 'reasons',
        'ai_status', 'ai_service', 'ai_whole', 'client_document_id', 'handled_by', 'handled_at',
    ];

    /** Il percorso sul disco non esce mai verso la pagina. */
    protected $hidden = ['path', 'disk'];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'document_date' => 'date',
            'expires_at' => 'date',
            'has_no_expiry' => 'boolean',
            'ai_whole' => 'boolean',
            'reference_year' => 'integer',
            'flags' => 'array',
            'reasons' => 'array',
            'handled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<DocumentIntake, $this> */
    public function intake(): BelongsTo
    {
        return $this->belongsTo(DocumentIntake::class, 'document_intake_id');
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<GrantApplicationDocument, $this> */
    public function applicationDocument(): BelongsTo
    {
        return $this->belongsTo(GrantApplicationDocument::class, 'grant_application_document_id');
    }

    /** @return BelongsTo<DocumentType, $this> */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    /** @param  Builder<DocumentIntakeFile>  $query */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereIn('status', self::OPEN);
    }

    /**
     * Un file già attribuito segue la visibilità della sua azienda.
     *
     * @param  Builder<DocumentIntakeFile>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $visible = $user->visibleClientIds();

        if ($visible !== null) {
            $query->where(fn (Builder $query) => $query->whereNull('client_id')->orWhereIn('client_id', $visible));
        }
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function hasFlag(string $flag): bool
    {
        return in_array($flag, $this->flags ?? [], true);
    }

    /**
     * Quello che serve ancora per archiviarlo.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $type = $this->documentType;

        return array_keys(array_filter([
            'azienda' => $this->client_id === null,
            'tipo' => $type === null,
            'data' => $type?->dateNeeded() === 'document_date' && $this->document_date === null,
            'scadenza' => $type?->dateNeeded() === 'expires_at' && $this->expires_at === null && ! $this->has_no_expiry,
            'anno' => $type?->requires_year === true && $this->reference_year === null,
        ]));
    }

    /** Pronto da confermare, o incerto. */
    public function settledStatus(): string
    {
        return $this->missing() === [] && array_intersect(self::DOUBTS, $this->flags ?? []) === [] ? self::READY : self::UNSURE;
    }
}
