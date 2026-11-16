<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un documento base richiesto all'avvio.
 *
 * Tabella separata da `grant_application_documents` perche' l'onboarding
 * PRECEDE qualunque pratica: i documenti si chiedono prima di sapere su quale
 * bando si lavorera'.
 *
 * @property int $id
 * @property int $client_onboarding_id
 * @property int $document_type_id
 * @property bool $is_mandatory
 * @property string $status
 * @property int|null $client_document_id
 * @property string|null $client_instructions
 * @property int $sort_order
 * @property-read DocumentType|null $documentType
 * @property-read ClientDocument|null $clientDocument
 */
class ClientOnboardingDocument extends Model
{
    use HasFactory;

    public const STATUS_MISSING = 'missing';

    public const STATUS_PROVIDED = 'provided';

    public const STATUS_VERIFIED = 'verified';

    protected $fillable = [
        'client_onboarding_id',
        'document_type_id',
        'is_mandatory',
        'status',
        'client_document_id',
        'client_instructions',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_mandatory' => 'boolean',
        ];
    }

    /** @return BelongsTo<ClientOnboarding, $this> */
    public function onboarding(): BelongsTo
    {
        return $this->belongsTo(ClientOnboarding::class, 'client_onboarding_id');
    }

    /** @return BelongsTo<DocumentType, $this> */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function clientDocument(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'client_document_id');
    }

    /**
     * Soddisfatto: il documento c'e' ed e' stato verificato.
     *
     * `provided` non basta, come per le pratiche: un documento caricato ma non
     * controllato potrebbe essere la pagina sbagliata.
     */
    public function isSatisfied(): bool
    {
        return $this->status === self::STATUS_VERIFIED;
    }

    public function displayTitle(): string
    {
        return $this->documentType->name ?? 'Documento';
    }

    public function clientStatusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PROVIDED => 'Ricevuto, in verifica',
            self::STATUS_VERIFIED => 'Verificato',
            default => 'Da caricare',
        };
    }
}
