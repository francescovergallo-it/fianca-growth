<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un elemento richiesto da una richiesta d'integrazione.
 *
 * Perché righe e non un campo di testo
 * ------------------------------------
 * Una richiesta d'integrazione chiede tre, cinque, dieci cose diverse, e
 * alcune le deve fornire l'impresa, altre lo studio, altre un terzo — il
 * tecnico, la banca. Tenerle in un testo significa non poter dire **che cosa
 * manca e a chi**: e quello che manca all'impresa è esattamente ciò che
 * l'Area Cliente deve mostrarle.
 *
 * @property int $id
 * @property int $integration_request_id
 * @property string $description
 * @property string $responsible
 * @property string $status
 * @property int|null $document_id
 */
class IntegrationRequestItem extends Model
{
    public const RESPONSIBLE_COMPANY = 'impresa';

    public const RESPONSIBLE_STUDIO = 'studio';

    public const RESPONSIBLE_THIRD = 'terzi';

    /** @var array<string, string> */
    public const RESPONSIBLES = [
        self::RESPONSIBLE_COMPANY => 'L\'impresa',
        self::RESPONSIBLE_STUDIO => 'Lo studio',
        self::RESPONSIBLE_THIRD => 'Un terzo (tecnico, banca…)',
    ];

    public const STATUS_REQUESTED = 'richiesto';

    public const STATUS_PROVIDED = 'fornito';

    /** Non si applica a questa pratica, con il motivo nelle note. */
    public const STATUS_NOT_APPLICABLE = 'non_applicabile';

    /** @var array<string, string> */
    public const STATUSES = [
        self::STATUS_REQUESTED => 'Da fornire',
        self::STATUS_PROVIDED => 'Fornito',
        self::STATUS_NOT_APPLICABLE => 'Non applicabile',
    ];

    protected $fillable = [
        'integration_request_id',
        'description',
        'responsible',
        'status',
        'document_id',
        'notes',
        'sort_order',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'responsible' => self::RESPONSIBLE_COMPANY,
        'status' => self::STATUS_REQUESTED,
    ];

    /** @return BelongsTo<IntegrationRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(IntegrationRequest::class, 'integration_request_id');
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'document_id');
    }

    public function responsibleLabel(): string
    {
        return self::RESPONSIBLES[$this->responsible] ?? $this->responsible;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function isForCompany(): bool
    {
        return $this->responsible === self::RESPONSIBLE_COMPANY;
    }

    /**
     * È stato fornito un documento, quando serviva?
     *
     * Un elemento marcato «fornito» senza nessun documento allegato è
     * un'affermazione: può essere giusta — alcune integrazioni si evadono con
     * una dichiarazione a voce nel portale — ma va distinta da quella con il
     * file, perché in un controllo la seconda si dimostra e la prima no.
     */
    public function providedWithoutDocument(): bool
    {
        return $this->status === self::STATUS_PROVIDED && $this->document_id === null;
    }
}
