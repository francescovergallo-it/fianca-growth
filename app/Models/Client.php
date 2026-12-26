<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\SyncsDriveCopies;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $sold_by
 * @property int|null $credited_to
 * @property string $tenant_id
 * @property string $company_name
 * @property string|null $vat_number
 * @property string|null $fiscal_code
 * @property string|null $rea_number
 * @property string|null $sector
 * @property string|null $ateco_code
 * @property string|null $ateco_description
 * @property string|null $activity_summary
 * @property string $company_size
 * @property int|null $employees_count Addetti dell'intera impresa: non sono le ULA dei bilanci.
 * @property Carbon|null $employees_counted_on
 * @property string|null $employees_source
 * @property int|null $fiscal_year_end_month
 * @property int|null $fiscal_year_end_day
 *                                         Classe dimensionale CALCOLATA dai bilanci, distinta da $company_size che e'
 *                                         il valore dichiarato in anagrafica e ammette anche startup.
 * @property string|null $company_size_computed
 * @property int|null $company_size_computed_year
 * @property bool $company_size_verified_by_operator
 * @property int|null $company_size_verified_by
 * @property Carbon|null $company_size_verified_at
 * @property string|null $company_size_note
 *                                          Identificativo del soggetto negli altri moduli FIANCA (nessuna logica oggi).
 * @property string|null $external_ref
 * @property string|null $legal_form
 * @property string|null $share_capital
 * @property string|null $address
 * @property string|null $registered_office_address
 * @property string|null $registered_office_city
 * @property string|null $registered_office_province
 * @property string|null $city
 * @property string|null $province
 * @property bool $is_multi_site
 * @property int $sites_count
 * @property string|null $contact_name
 * @property string|null $contact_email
 * @property string|null $notification_email
 * @property string|null $pec
 * @property string|null $sdi_code
 * @property string|null $contact_phone
 * @property string|null $notes
 * @property string|null $google_drive_folder_id
 * @property bool $ai_processing_consent
 * @property bool $notion_sync_enabled
 *
 * Contatori presenti solo quando la query usa `withCount`.
 * @property int|null $open_applications_count
 * @property int|null $projects_count
 * @property Carbon|null $ai_processing_consent_at
 * @property int|null $ai_processing_consent_by
 * @property string|null $ai_processing_consent_note
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Client extends Model
{
    use BelongsToTenant, HasFactory, SoftDeletes, SyncsDriveCopies;

    public const HEADCOUNT_VISURA = 'visura';

    public const HEADCOUNT_MANUAL = 'manuale';

    protected $fillable = [
        'sold_by',
        'credited_to',
        'tenant_id',
        'company_name',
        'vat_number',
        'fiscal_code',
        'rea_number',
        'sector',
        'ateco_code',

        /*
         * L'ATECO EFFETTIVO, distinto da quello della visura.
         *
         * Le societa' non aggiornano il codice quando l'attivita' cambia, e
         * quello vero emerge dal colloquio o dalle fatture. Non si sovrascrive
         * la visura: la discrepanza fra i due e' essa stessa
         * un'informazione, e in sede di controllo «perche' avete dichiarato un
         * codice diverso dalla visura» vuole una risposta.
         */
        'ateco_effective_code',
        'ateco_effective_description',
        'ateco_effective_note',

        // Da statuto o atto costitutivo: tutte le attivita' esercitabili.
        'business_purpose',
        'business_purpose_document_id',
        'ateco_description',

        // Di che cosa si occupa davvero, in poche righe.
        'activity_summary',
        'company_size',
        'employees_count',
        'employees_counted_on',
        'employees_source',
        'company_size_note',
        'external_ref',
        'legal_form',
        'share_capital',
        'address',
        'registered_office_address',
        'registered_office_city',
        'registered_office_province',
        'city',
        'province',
        'is_multi_site',
        'sites_count',
        'contact_name',
        'contact_email',
        'notification_email',
        'pec',
        'sdi_code',
        'contact_phone',
        'notes',
        'google_drive_folder_id',
        'ai_processing_consent',
        'notion_sync_enabled',
        'ai_processing_consent_at',
        'ai_processing_consent_by',
        'ai_processing_consent_note',
        'created_by',
        'updated_by',
        'fiscal_year_end_month',
        'fiscal_year_end_day',
    ];

    /**
     * Il consenso AI parte sempre negato, anche su un'istanza appena creata
     * e non ricaricata: il gateway deve poterlo valutare senza ambiguità.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'ai_processing_consent' => false,
    ];

    protected function casts(): array
    {
        return [
            /*
             * La chiusura dell'esercizio, per il periodo de minimis della
             * pesca: tre esercizi finanziari, non 36 mesi mobili. Interi e non
             * una data, perche' la chiusura si ripete ogni anno.
             */
            'fiscal_year_end_month' => 'integer',
            'fiscal_year_end_day' => 'integer',

            'is_multi_site' => 'boolean',
            'employees_count' => 'integer',
            'employees_counted_on' => 'date',
            'share_capital' => 'decimal:2',
            'ai_processing_consent' => 'boolean',
            'notion_sync_enabled' => 'boolean',
            'company_size_verified_by_operator' => 'boolean',
            'company_size_verified_at' => 'datetime',
            'company_size_computed_year' => 'integer',
            'ai_processing_consent_at' => 'datetime',
        ];
    }

    /**
     * Registra il consenso al trattamento tramite AI, con data e autore:
     * senza quei due dati il consenso non è dimostrabile.
     */
    public function grantAiConsent(User $actor, ?string $note = null): void
    {
        $this->update([
            'ai_processing_consent' => true,
            'ai_processing_consent_at' => now(),
            'ai_processing_consent_by' => $actor->id,
            'ai_processing_consent_note' => $note,
        ]);
    }

    public function revokeAiConsent(User $actor, ?string $note = null): void
    {
        $this->update([
            'ai_processing_consent' => false,
            'ai_processing_consent_at' => now(),
            'ai_processing_consent_by' => $actor->id,
            'ai_processing_consent_note' => $note,
        ]);
    }

    /**
     * Limita la query ai clienti visibili all'utente.
     * Stessa logica di Project::visibleTo, applicata alla chiave primaria.
     */
    #[Scope]
    protected function visibleTo(Builder $query, ?User $user): void
    {
        if ($user === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $clientIds = $user->visibleClientIds();

        // null = nessun limite (admin)
        if ($clientIds === null) {
            return;
        }

        $query->whereIn($query->getModel()->getTable().'.id', $clientIds);
    }

    /**
     * I mandati professionali di questo cliente.
     *
     * Il nome al plurale non e' estetica: la rotta usa `{mandate}` e
     * `scopeBindings()` cerca `mandates()` sul genitore. Senza, il mandato di
     * un'altra azienda darebbe 500 invece di 404.
     *
     * @return HasMany<Mandate, $this>
     */
    public function mandates(): HasMany
    {
        return $this->hasMany(Mandate::class);
    }

    /**
     * Le richieste di documenti fatte a questo cliente.
     *
     * Il nome al plurale conta: la rotta usa `{documentRequest}` e
     * `scopeBindings()` cerca sul genitore `documentRequests()`. Con un nome
     * diverso la rotta risponderebbe 500 invece di 404.
     *
     * @return HasMany<DocumentRequest, $this>
     */
    public function documentRequests(): HasMany
    {
        return $this->hasMany(DocumentRequest::class);
    }

    /**
     * I dati aziendali proposti dal cliente. Plurale per scopeBindings(),
     * come sopra: la rotta usa `{profileProposal}`.
     *
     * @return HasMany<ClientProfileProposal, $this>
     */
    public function profileProposals(): HasMany
    {
        return $this->hasMany(ClientProfileProposal::class);
    }

    /**
     * Codici ATECO secondari, dell'azienda o delle sue unita' locali.
     *
     * @return HasMany<ClientAtecoCode, $this>
     */
    public function atecoCodes(): HasMany
    {
        return $this->hasMany(ClientAtecoCode::class);
    }

    /**
     * Il codice ATECO da usare: l'effettivo se c'e', altrimenti la visura.
     */
    public function effectiveAtecoCode(): ?string
    {
        return filled($this->ateco_effective_code)
            ? $this->ateco_effective_code
            : $this->ateco_code;
    }

    /**
     * L'ATECO dichiarato in visura differisce da quello reale.
     *
     * Non e' un errore: e' la situazione normale di molte societa'. Va pero'
     * mostrata, perche' chi compila una domanda deve sapere quale dei due sta
     * usando.
     */
    public function hasAtecoDiscrepancy(): bool
    {
        return filled($this->ateco_effective_code)
            && filled($this->ateco_code)
            && $this->ateco_effective_code !== $this->ateco_code;
    }

    /**
     * Amministratori, soci e legale rappresentante (persone fisiche).
     *
     * Le societa' socie non stanno qui: stanno in `participations()`, perche'
     * di una societa' serve la visura, non la carta d'identita'.
     *
     * @return HasMany<ClientPerson, $this>
     */
    public function people(): HasMany
    {
        return $this->hasMany(ClientPerson::class);
    }

    /**
     * Le societa' partecipate da questa azienda.
     *
     * @return HasMany<ClientParticipation, $this>
     */
    public function participations(): HasMany
    {
        return $this->hasMany(ClientParticipation::class, 'owner_client_id');
    }

    /**
     * Le societa' che partecipano a questa azienda.
     *
     * Serve quanto la precedente: il dimensionamento aggregato guarda in
     * entrambe le direzioni, e chi possiede chi cambia il conto.
     *
     * @return HasMany<ClientParticipation, $this>
     */
    public function participatedBy(): HasMany
    {
        return $this->hasMany(ClientParticipation::class, 'participated_client_id');
    }

    /** @return HasMany<ClientSite, $this> */
    public function sites(): HasMany
    {
        return $this->hasMany(ClientSite::class);
    }

    /**
     * Utenti dello studio a cui questo cliente è assegnato.
     */
    /** @return BelongsToMany<User, $this> */
    public function assignedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'client_user_assignments')
            ->withTimestamps();
    }

    /** @return HasMany<Project, $this> */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /** @return HasMany<ClientOperator, $this> */
    public function operators(): HasMany
    {
        return $this->hasMany(ClientOperator::class);
    }

    /**
     * Archivio documentale dell'azienda.
     *
     * Il nome NON è arbitrario: `scopeBindings()` sulle rotte
     * `/clients/{client}/documenti/{clientDocument}` cerca una relazione
     * chiamata `clientDocuments` per verificare che il documento appartenga
     * davvero a questa azienda. Rinominarla fa rispondere 500 a quelle rotte.
     *
     * @return HasMany<ClientDocument, $this>
     */
    public function clientDocuments(): HasMany
    {
        return $this->hasMany(ClientDocument::class);
    }

    /**
     * Pratiche di finanza agevolata dell'azienda.
     *
     * @return HasMany<GrantApplication, $this>
     */
    public function grantApplications(): HasMany
    {
        return $this->hasMany(GrantApplication::class);
    }

    /**
     * Dati economici per esercizio, dal piu' recente.
     *
     * @return HasMany<ClientFinancial, $this>
     */
    public function financials(): HasMany
    {
        return $this->hasMany(ClientFinancial::class)->orderByDesc('year');
    }

    /**
     * Registro degli aiuti ricevuti, dal piu' recente.
     *
     * @return HasMany<ClientStateAid, $this>
     */
    public function stateAids(): HasMany
    {
        return $this->hasMany(ClientStateAid::class)->orderByDesc('granted_at');
    }

    /**
     * Percorso di avvio.
     *
     * Plurale nel nome della relazione perche' scopeBindings() sulle rotte
     * /clients/{client}/avvio/{onboarding} cerca `onboardings`, anche se a
     * database l'indice unico ne ammette uno solo per azienda.
     *
     * @return HasMany<ClientOnboarding, $this>
     */
    public function onboardings(): HasMany
    {
        return $this->hasMany(ClientOnboarding::class);
    }

    /**
     * Bisogni dell'azienda.
     *
     * Il nome NON e' arbitrario: scopeBindings() sulle rotte
     * /clients/{client}/bisogni/{need} cerca una relazione chiamata `needs`.
     *
     * @return HasMany<ClientNeed, $this>
     */
    public function needs(): HasMany
    {
        return $this->hasMany(ClientNeed::class);
    }

    /**
     * Opportunita' di finanziamento.
     *
     * Stesso vincolo sul nome: le rotte
     * /clients/{client}/opportunita/{opportunity} cercano `opportunities`.
     *
     * @return HasMany<GrantOpportunity, $this>
     */
    public function opportunities(): HasMany
    {
        return $this->hasMany(GrantOpportunity::class)->orderByDesc('score');
    }

    /**
     * Fornitori dell'azienda.
     *
     * @return HasMany<Supplier, $this>
     */
    public function suppliers(): HasMany
    {
        return $this->hasMany(Supplier::class)->orderBy('name');
    }

    /**
     * Note interne: verbali di riunione, appunti.
     *
     * Il nome NON e' `notes()`: `clients.notes` e' una colonna di testo
     * libero, e una relazione omonima sarebbe oscurata dall'attributo —
     * `$client->notes` restituirebbe la stringa e `with('notes')` esploderebbe.
     *
     * @return HasMany<ClientNote, $this>
     */
    public function internalNotes(): HasMany
    {
        return $this->hasMany(ClientNote::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
