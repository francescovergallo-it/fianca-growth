<?php

namespace App\Models;

use App\Enums\GrantApplicationStatus;
use App\Enums\GrantPhase;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un documento che una pratica deve avere.
 *
 * La riga nasce `missing` quando la pratica viene creata, dall'elenco dei
 * requisiti del bando. Si collega a un `client_document` quando il documento
 * arriva — o quando se ne trova uno già valido in archivio.
 *
 * Questa è la tabella che evita al cliente di ricaricare la visura per ogni
 * bando.
 *
 * @property int $id
 * @property int $grant_application_id
 * @property int|null $grant_document_requirement_id
 * @property int|null $client_document_id
 * @property int|null $document_type_id
 * @property GrantPhase $phase
 * @property bool $is_mandatory
 * @property string $status
 * @property string|null $title
 * @property Carbon|null $due_date
 * @property Carbon|null $delivered_at
 * @property string|null $note
 * @property string|null $google_drive_file_id
 * @property string|null $google_drive_file_url
 * @property int|null $migrated_from_checklist_id
 * @property int $sort_order
 * @property int $phase_number
 * @property bool $needs_review
 * @property string $origin
 * @property string|null $client_instructions
 * @property Carbon|null $not_required_at
 * @property string|null $not_required_cause
 * @property string|null $not_required_reason
 * @property int|null $not_required_by
 * @property-read User|null $notRequiredBy
 * @property-read GrantApplication|null $application
 * @property-read ClientDocument|null $clientDocument
 * @property-read DocumentType|null $documentType
 * @property-read GrantDocumentRequirement|null $requirement
 */
class GrantApplicationDocument extends Model
{
    use HasFactory;

    /** Nessun documento collegato. */
    public const STATUS_MISSING = 'missing';

    /** Documento presente, in attesa di verifica. */
    public const STATUS_PROVIDED = 'provided';

    /** Documento presente e verificato. */
    public const STATUS_VERIFIED = 'verified';

    /** Documento presente ma rifiutato: il cliente ne deve caricare un altro. */
    public const STATUS_REJECTED = 'rejected';

    /** Documento presente ma scaduto: va aggiornato. */
    public const STATUS_EXPIRED = 'expired';

    /** Ereditato dal bando. */
    public const ORIGIN_PROGRAM = 'program';

    /** Aggiunto su questa pratica: il bando non lo tocca. */
    public const ORIGIN_APPLICATION = 'application';

    /** Non richiesto perché il bando non lo chiede più. */
    public const CAUSE_PROGRAM = 'program';

    /** Non richiesto per scelta, su questa pratica soltanto. */
    public const CAUSE_APPLICATION = 'application';

    /** Torna a essere richiesto. */
    public const REQUIRED = [
        'not_required_at' => null,
        'not_required_cause' => null,
        'not_required_reason' => null,
        'not_required_by' => null,
    ];

    protected $fillable = [
        'grant_application_id',
        'grant_document_requirement_id',
        'client_document_id',
        'document_type_id',
        'phase',

        // Il numero del SAL; nelle altre fasi è sempre 1.
        'phase_number',
        'needs_review',
        'is_mandatory',
        'status',
        'title',
        'due_date',
        'delivered_at',
        'note',
        'google_drive_file_id',
        'google_drive_file_url',
        'linked_by',
        'linked_at',
        'sort_order',
        'origin',
        'client_instructions',
        'not_required_at',
        'not_required_cause',
        'not_required_reason',
        'not_required_by',
    ];

    /**
     * Il default della colonna, visibile anche subito dopo `create()`.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'phase_number' => 1,
        'origin' => self::ORIGIN_PROGRAM,
    ];

    protected function casts(): array
    {
        return [
            'phase' => GrantPhase::class,
            'phase_number' => 'integer',
            'needs_review' => 'boolean',
            'is_mandatory' => 'boolean',
            'due_date' => 'date',
            'delivered_at' => 'date',
            'linked_at' => 'datetime',
            'not_required_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function clientDocument(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'client_document_id');
    }

    /** @return BelongsTo<DocumentType, $this> */
    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    /** @return BelongsTo<GrantDocumentRequirement, $this> */
    public function requirement(): BelongsTo
    {
        return $this->belongsTo(GrantDocumentRequirement::class, 'grant_document_requirement_id');
    }

    /** @return BelongsTo<User, $this> */
    public function notRequiredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'not_required_by');
    }

    public function hasFile(): bool
    {
        return $this->client_document_id !== null || filled($this->google_drive_file_id) || filled($this->google_drive_file_url);
    }

    public function originLabel(): string
    {
        return $this->origin === self::ORIGIN_APPLICATION ? 'Aggiunto qui' : 'Dal bando';
    }

    /**
     * Le istruzioni per il cliente: quelle scritte qui, o quelle del bando.
     */
    public function instructionsForClient(): ?string
    {
        return $this->client_instructions ?? $this->requirement->client_instructions ?? null;
    }

    /**
     * Quanti giorni al massimo può avere il documento, per questo bando.
     */
    public function maxAgeDays(): ?int
    {
        return $this->requirement?->max_age_days;
    }

    /**
     * Lo stato che questo file darebbe al documento richiesto.
     */
    public function statusFor(?ClientDocument $file): string
    {
        return match (true) {
            $file === null => self::STATUS_MISSING,
            $file->isRejected() => self::STATUS_REJECTED,
            $file->validUntil($this->maxAgeDays())?->lessThan(Carbon::today()) === true => self::STATUS_EXPIRED,
            $file->isVerified() => self::STATUS_VERIFIED,
            default => self::STATUS_PROVIDED,
        };
    }

    /**
     * Risponde a questo documento con un file già in archivio.
     */
    public function attach(ClientDocument $file, ?User $actor): void
    {
        $note = "Collegato dall'archivio aziendale.";

        $this->update([
            'client_document_id' => $file->id,
            'status' => $this->statusFor($file),
            'delivered_at' => $file->document_date ?? Carbon::today(),
            'linked_by' => $actor?->id,
            'linked_at' => Carbon::now(),
            'note' => str_contains((string) $this->note, $note) ? $this->note : trim($this->note."\n".$note),
        ]);
    }

    /**
     * Soddisfatto: il documento c'è ed è utilizzabile.
     *
     * `provided` NON basta per i controlli di avanzamento: un documento
     * caricato ma non verificato potrebbe essere la pagina sbagliata.
     */
    public function isSatisfied(): bool
    {
        return $this->status === self::STATUS_VERIFIED;
    }

    /**
     * Blocca l'avanzamento della pratica.
     */
    public function blocksProgress(): bool
    {
        return $this->is_mandatory && ! $this->isSatisfied();
    }

    /**
     * Etichetta leggibile dal cliente.
     */
    public function clientStatusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_MISSING => 'Da caricare',
            self::STATUS_PROVIDED => 'In verifica',
            self::STATUS_VERIFIED => 'Accettato',
            self::STATUS_REJECTED, self::STATUS_EXPIRED => 'Da sostituire',
            default => 'Da caricare',
        };
    }

    /** Aspetta un file dal cliente: quello che ha già mandato lo guarda lo studio. */
    public function needsUpload(): bool
    {
        return ! in_array($this->status, [self::STATUS_PROVIDED, self::STATUS_VERIFIED], true);
    }

    /**
     * Perché va sostituito. C'è sempre: senza, si ricarica lo stesso file.
     */
    public function replacementReason(): ?string
    {
        return match ($this->status) {
            self::STATUS_REJECTED => $this->clientDocument?->rejectionReason() ?? ClientDocument::REJECTED_WITHOUT_REASON,
            self::STATUS_EXPIRED => ClientDocument::expiredReason($this->clientDocument?->validUntil($this->maxAgeDays())),
            default => null,
        };
    }

    public function displayTitle(): string
    {
        // `??` ha semantica isset: valuta l'accesso senza errore anche se
        // la relazione e' nulla, quindi `?->` qui sarebbe ridondante.
        return $this->title
            ?? $this->documentType->name
            ?? $this->requirement->documentType->name
            ?? 'Documento';
    }

    public function phaseKey(): string
    {
        return $this->phase->key($this->phase_number);
    }

    public function phaseLabel(): string
    {
        return $this->phase->label($this->phase_number);
    }

    /**
     * Solo i documenti richiesti, e solo delle fasi aperte.
     *
     * È il filtro UNICO di tutto quello che arriva al cliente: Home, pagina
     * della pratica, assistente, caricamento, avvisi. Una pratica senza righe
     * di fase è nata prima delle fasi: vale la regola di `beforePhases()`.
     *
     * @param  Builder<GrantApplicationDocument>  $query
     */
    #[Scope]
    protected function inOpenPhases(Builder $query): void
    {
        $table = $this->getTable();
        $application = [GrantPhase::Application->value, GrantPhase::Evaluation->value];

        // Pratica arrivata a domanda già presentata: quei documenti li ha lo studio, non si chiedono al cliente.
        $query->where(fn (Builder $q) => $q
            ->whereNotIn($table.'.phase', $application)
            ->orWhereNotExists(fn ($imported) => $imported->selectRaw('1')
                ->from('grant_applications as gi')
                ->whereColumn('gi.id', $table.'.grant_application_id')
                ->whereNotNull('gi.import_started_at')));

        $query->whereNull($table.'.not_required_at')->where(function (Builder $q) use ($table, $application): void {
            $q->whereExists(fn ($p) => $p->selectRaw('1')
                ->from('grant_application_phases as gap')
                ->whereColumn('gap.grant_application_id', $table.'.grant_application_id')
                ->whereColumn('gap.number', $table.'.phase_number')
                ->where(fn ($w) => $w
                    ->whereColumn('gap.phase', $table.'.phase')
                    ->orWhere(fn ($v) => $v
                        ->where($table.'.phase', GrantPhase::Evaluation->value)
                        ->where('gap.phase', GrantPhase::Application->value))))
                ->orWhere(fn (Builder $old) => $old
                    ->whereNotExists(fn ($p) => $p->selectRaw('1')
                        ->from('grant_application_phases as gap')
                        ->whereColumn('gap.grant_application_id', $table.'.grant_application_id'))
                    ->where(fn (Builder $w) => $w
                        ->whereIn($table.'.phase', $application)
                        ->orWhereExists(fn ($a) => $a->selectRaw('1')
                            ->from('grant_applications as ga')
                            ->whereColumn('ga.id', $table.'.grant_application_id')
                            ->whereIn('ga.status', GrantApplicationStatus::grantedValues()))));
        });
    }

    /**
     * I documenti che questa pratica chiede davvero.
     *
     * @param  Builder<GrantApplicationDocument>  $query
     */
    #[Scope]
    protected function required(Builder $query): void
    {
        $query->whereNull($this->getTable().'.not_required_at');
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_MISSING => 'Mancante',
            self::STATUS_PROVIDED => 'Consegnato',
            self::STATUS_VERIFIED => 'Verificato',
            self::STATUS_REJECTED => 'Rifiutato',
            self::STATUS_EXPIRED => 'Scaduto',
        ];
    }

    /**
     * @param  Builder<GrantApplicationDocument>  $query
     */
    #[Scope]
    protected function mandatory(Builder $query): void
    {
        $query->where('is_mandatory', true);
    }

    /**
     * @param  Builder<GrantApplicationDocument>  $query
     */
    #[Scope]
    protected function outstanding(Builder $query): void
    {
        $query->whereNot('status', self::STATUS_VERIFIED);
    }
}
