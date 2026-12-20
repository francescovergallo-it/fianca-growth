<?php

namespace App\Models;

use App\Enums\ClientNotificationType;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una notifica destinata a un utente cliente.
 *
 * `title` e `body` contengono testo **già scritto per il cliente**. Non si
 * costruisce la frase a video partendo dal modello: la frase si scrive una
 * volta, quando la notifica nasce, dalla stessa persona o dallo stesso
 * servizio che conosce il contesto. Così non esiste un secondo momento in cui
 * qualcuno possa renderizzare per sbaglio un campo interno.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $client_id
 * @property int $user_id
 * @property int|null $alert_id
 * @property int|null $grant_application_id
 * @property ClientNotificationType $type
 * @property string $title
 * @property string $body
 * @property string|null $action_route
 * @property int|null $action_parameter
 * @property Carbon|null $read_at
 * @property Carbon|null $digested_at
 * @property string $dedupe_key
 * @property Carbon $created_at
 */
class ClientNotification extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'client_id',
        'user_id',
        'alert_id',
        'grant_application_id',
        'type',
        'title',
        'body',
        'action_route',
        'action_parameter',
        'read_at',
        'digested_at',
        'dedupe_key',
    ];

    protected function casts(): array
    {
        return [
            'type' => ClientNotificationType::class,
            'read_at' => 'datetime',
            'digested_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Alert, $this> */
    public function alert(): BelongsTo
    {
        return $this->belongsTo(Alert::class);
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    public function isUnread(): bool
    {
        return $this->read_at === null;
    }

    /**
     * Il link della notifica, costruito dal nome di rotta.
     *
     * Si costruisce qui e non si salva: un URL assoluto salvato in tabella
     * sopravvive a un cambio di dominio solo per caso. Una rotta sparita
     * restituisce null invece di far esplodere la pagina — una notifica senza
     * link resta leggibile.
     */
    public function actionUrl(): ?string
    {
        if ($this->action_route === null) {
            return null;
        }

        if (! app('router')->has($this->action_route)) {
            return null;
        }

        return $this->action_parameter === null
            ? route($this->action_route)
            : route($this->action_route, $this->action_parameter);
    }

    /**
     * Le notifiche di un utente.
     *
     * Il filtro è su `user_id` E `client_id`: il secondo è ridondante oggi,
     * ma se un utente venisse spostato da un'azienda a un'altra le notifiche
     * della vecchia non lo seguirebbero.
     *
     * @param  Builder<ClientNotification>  $query
     */
    #[Scope]
    protected function forUser(Builder $query, User $user): void
    {
        $query->where('user_id', $user->id)
            ->where('client_id', $user->client_id);
    }

    /**
     * Le notifiche di un utente su tutte le aziende che segue.
     *
     * Per il riepilogo email e per l'apertura da un link: in pagina vale
     * sempre `forUser`, un'azienda alla volta.
     *
     * @param  Builder<ClientNotification>  $query
     */
    #[Scope]
    protected function forAllCompaniesOf(Builder $query, User $user): void
    {
        $query->where('user_id', $user->id)
            ->whereIn('client_id', $user->companyIds());
    }

    /**
     * @param  Builder<ClientNotification>  $query
     */
    #[Scope]
    protected function unread(Builder $query): void
    {
        $query->whereNull('read_at');
    }

    /**
     * Non ancora inserite in un riepilogo email.
     *
     * @param  Builder<ClientNotification>  $query
     */
    #[Scope]
    protected function notYetDigested(Builder $query): void
    {
        $query->whereNull('digested_at');
    }
}
