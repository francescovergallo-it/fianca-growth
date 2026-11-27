<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una delega: chi autorizza chi, a fare cosa, entro quali limiti.
 *
 * ⚠️ Fa parte del **modulo bloccato** (§10 del brief sulla rendicontazione):
 * l'uso di firma e timbro non si implementa finché non arriva il parere legale.
 * Questo è solo il **registro** dei mandati, che esiste già su carta e che è
 * utile avere in un posto solo con le sue scadenze.
 *
 * Non si chiama `Mandate` perché quello esiste già ed è il **mandato
 * professionale** — l'incarico con cui lo studio viene pagato. Dare lo stesso
 * nome a due cose diverse sarebbe il modo di cercare un giorno le condizioni
 * economiche in mezzo alle procure.
 *
 * Senza documento firmato è un appunto
 * ------------------------------------
 * `signed_document_id` nullo significa che la delega è stata **registrata** ma
 * non ancora documentata. Trattarla come valida farebbe agire su
 * un'autorizzazione che esiste solo nel database.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $client_id
 * @property int|null $grant_application_id
 * @property string $grantor_name
 * @property string|null $grantor_role
 * @property string $agent_name
 * @property string $scope
 * @property string|null $limits
 * @property Carbon|null $valid_from
 * @property Carbon|null $valid_to
 * @property int|null $signed_document_id
 * @property Carbon|null $revoked_at
 */
class Delegation extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'client_id',
        'grant_application_id',
        'grantor_person_id',
        'grantor_name',
        'grantor_role',
        'agent_user_id',
        'agent_name',
        'scope',
        'limits',

        // La delega autorizza l'uso di timbro e firma solo se lo dice: non si deduce dal testo.
        'covers_signature_use',
        'valid_from',
        'valid_to',
        'signed_document_id',
        'revoked_at',
        'revocation_note',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'valid_from' => 'date',
            'valid_to' => 'date',
            'revoked_at' => 'date',
            'covers_signature_use' => 'boolean',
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

    /** @return BelongsTo<ClientDocument, $this> */
    public function signedDocument(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'signed_document_id');
    }

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * La delega è documentata da un atto firmato?
     *
     * Senza, è un appunto: agire su di essa significherebbe agire su
     * un'autorizzazione che esiste solo nel database.
     */
    public function isDocumented(): bool
    {
        return $this->signed_document_id !== null;
    }

    /**
     * È in vigore a una data?
     *
     * Pretende **tutte e tre** le condizioni: non revocata, documentata, e
     * dentro le date. Una sola che manca la rende inutilizzabile, e
     * accontentarsi di due su tre è il modo di usare una delega scaduta
     * perché «il documento c'è».
     */
    public function isInForce(?Carbon $riferimento = null): bool
    {
        if ($this->isRevoked() || ! $this->isDocumented()) {
            return false;
        }

        $riferimento ??= Carbon::today();

        if ($this->valid_from !== null && $this->valid_from->greaterThan($riferimento)) {
            return false;
        }

        if ($this->valid_to !== null && $this->valid_to->lessThan($riferimento)) {
            return false;
        }

        return true;
    }

    /**
     * Perché non è utilizzabile, se non lo è.
     *
     * Un booleano non basta a chi deve rimediare: «revocata il 3 marzo» si
     * risolve con una delega nuova, «manca il documento firmato» si risolve
     * caricandolo, e «scade fra due giorni» si risolve prima che sia tardi.
     */
    public function problem(?Carbon $riferimento = null): ?string
    {
        $riferimento ??= Carbon::today();

        if ($this->isRevoked()) {
            return sprintf(
                'Delega revocata il %s%s.',
                $this->revoked_at?->format('d/m/Y') ?? '—',
                filled($this->revocation_note) ? ': '.$this->revocation_note : ''
            );
        }

        if (! $this->isDocumented()) {
            return 'Manca il mandato firmato: la delega è registrata ma non documentata, '
                .'e agire su di essa significherebbe agire su un\'autorizzazione che esiste '
                .'solo qui.';
        }

        if ($this->valid_from !== null && $this->valid_from->greaterThan($riferimento)) {
            return sprintf('La delega decorre dal %s.', $this->valid_from->format('d/m/Y'));
        }

        if ($this->valid_to !== null && $this->valid_to->lessThan($riferimento)) {
            return sprintf('La delega è scaduta il %s.', $this->valid_to->format('d/m/Y'));
        }

        return null;
    }

    /**
     * Scade entro N giorni?
     *
     * Serve agli avvisi: una delega che scade è un lavoro che si ferma, e
     * accorgersene il giorno dopo costa una firma da riprendere.
     */
    public function expiringWithin(int $giorni, ?Carbon $riferimento = null): bool
    {
        if ($this->valid_to === null || $this->isRevoked()) {
            return false;
        }

        $diff = (int) ($riferimento ?? Carbon::today())->diffInDays($this->valid_to, false);

        return $diff >= 0 && $diff <= $giorni;
    }
}
