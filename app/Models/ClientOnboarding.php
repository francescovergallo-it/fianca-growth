<?php

namespace App\Models;

use App\Enums\OnboardingStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Percorso di avvio di un nuovo cliente.
 *
 * L'appuntamento ha DUE date: `appointment_proposed_at`, che propone il
 * cliente, e `appointment_at`, che conferma lo studio. Con un solo campo una
 * proposta del cliente sembrerebbe un appuntamento preso, e qualcuno non si
 * presenterebbe.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $client_id
 * @property OnboardingStatus $status
 * @property Carbon|null $requested_at
 * @property Carbon|null $appointment_proposed_at
 * @property string|null $appointment_proposal_note
 * @property Carbon|null $appointment_at
 * @property int|null $appointment_confirmed_by
 * @property string|null $google_calendar_event_id
 * @property int|null $owner_user_id
 * @property string|null $notes
 * @property string|null $client_notes
 * @property Carbon|null $completed_at
 * @property-read Collection<int, ClientOnboardingDocument> $documents
 */
class ClientOnboarding extends Model
{
    use BelongsToTenant;
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'client_id',
        'status',
        'requested_at',
        'appointment_proposed_at',
        'appointment_proposal_note',
        'appointment_at',
        'appointment_confirmed_by',
        'google_calendar_event_id',
        'owner_user_id',
        'notes',
        'client_notes',
        'completed_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => OnboardingStatus::class,
            'requested_at' => 'date',
            'appointment_proposed_at' => 'datetime',
            'appointment_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /** @return HasMany<ClientOnboardingDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(ClientOnboardingDocument::class)
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * L'appuntamento e' confermato dallo studio, non solo proposto.
     */
    public function hasConfirmedAppointment(): bool
    {
        return $this->appointment_at !== null;
    }

    /**
     * C'e' una proposta del cliente ancora senza risposta.
     */
    public function hasPendingProposal(): bool
    {
        return $this->appointment_proposed_at !== null && $this->appointment_at === null;
    }

    /**
     * Documenti base ancora mancanti.
     *
     * @return array<int, string>
     */
    public function missingMandatoryDocuments(): array
    {
        return $this->documents
            ->where('is_mandatory', true)
            ->filter(fn (ClientOnboardingDocument $document): bool => ! $document->isSatisfied())
            ->map(fn (ClientOnboardingDocument $document): string => $document->displayTitle())
            ->values()
            ->all();
    }

    public function progressPercent(): int
    {
        return (int) round(($this->status->step() / OnboardingStatus::totalSteps()) * 100);
    }
}
