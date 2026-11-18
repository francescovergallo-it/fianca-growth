<?php

namespace App\Models\Concerns;

use App\Services\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Isolamento per studio: filtro in lettura, timbro in scrittura.
 *
 * Due meccanismi, e il secondo conta quanto il primo. Un global scope che
 * filtra correttamente su righe **timbrate male** non isola niente: la riga
 * dello studio 2 archiviata come `default` sparisce per il suo proprietario e
 * compare a chi non c'entra.
 *
 * Da dove arriva il timbro, in ordine
 * -----------------------------------
 * 1. `tenant_id` passato a mano: vince sempre, ed è la via dei job che sanno
 *    di chi sono i dati;
 * 2. **dal genitore**: `client_id`, `grant_application_id`, `project_id`,
 *    `assistant_conversation_id`, `user_id`. È la via che salva i job in coda,
 *    dove non c'è nessun utente autenticato da cui dedurre lo studio: il
 *    documento di un cliente dello studio 2 resta dello studio 2 anche se lo
 *    crea il worker alle tre di notte;
 * 3. il tenant della richiesta corrente;
 * 4. il tenant di default.
 *
 * Il passaggio 2 non è un lusso: senza, ogni riga creata fuori da una
 * richiesta web finirebbe su `default`, e il danno si vedrebbe mesi dopo come
 * «mancano dei documenti» sul cliente di un altro studio.
 */
trait BelongsToTenant
{
    /**
     * Da quale colonna si risale allo studio, e in che tabella guardare.
     *
     * L'ordine conta: si usa la prima colonna presente e valorizzata. Il
     * cliente viene prima perché è il legame più diretto.
     *
     * @var array<string, string>
     */
    private static array $tenantDerivations = [
        'client_id' => 'clients',
        'grant_application_id' => 'grant_applications',
        'project_id' => 'projects',
        'assistant_conversation_id' => 'assistant_conversations',
        'user_id' => 'users',
    ];

    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $query): void {
            if (! config('fianca.tenancy_enforced')) {
                return;
            }

            $context = app(TenantContext::class);

            // Il superadmin vede tutti gli studi: è il suo unico potere
            // esclusivo oltre alla gestione degli studi stessi.
            if ($context->bypassesScope()) {
                return;
            }

            $tenantId = $context->tenantId();

            // Nessun tenant = nessun filtro: console e coda attraversano tutti
            // gli studi di proposito. Vedi TenantContext.
            if ($tenantId === null) {
                return;
            }

            $query->where($query->getModel()->getTable().'.tenant_id', $tenantId);
        });

        static::creating(function (Model $model): void {
            if (blank($model->getAttribute('tenant_id'))) {
                $model->setAttribute('tenant_id', static::resolveTenantForNewModel($model));
            }
        });
    }

    /**
     * Lo studio di una riga che sta nascendo.
     */
    protected static function resolveTenantForNewModel(Model $model): string
    {
        $dalGenitore = static::tenantFromParent($model);

        if ($dalGenitore !== null) {
            return $dalGenitore;
        }

        $context = app(TenantContext::class);

        return $context->tenantId() ?? $context->defaultTenantId();
    }

    /**
     * Risale allo studio dal genitore della riga.
     */
    protected static function tenantFromParent(Model $model): ?string
    {
        foreach (self::$tenantDerivations as $colonna => $tabella) {
            if ($colonna === $model->getKeyName()) {
                continue;
            }

            $valore = $model->getAttribute($colonna);

            if (blank($valore)) {
                continue;
            }

            $tenantId = DB::table($tabella)->where('id', $valore)->value('tenant_id');

            if (filled($tenantId)) {
                return (string) $tenantId;
            }
        }

        return null;
    }

    /**
     * Query senza filtro tenant, per comandi di manutenzione e migrazioni dati.
     */
    public static function withoutTenancy(): Builder
    {
        return static::query()->withoutGlobalScope('tenant');
    }

    /**
     * Dimentica il tenant risolto. Mantenuto per compatibilità: la cache ora
     * vive in TenantContext, uno per richiesta invece di uno per modello.
     */
    public static function flushResolvedTenantIds(): void
    {
        app(TenantContext::class)->forget();
    }

    /**
     * Verifica che questa riga appartenga allo studio indicato.
     *
     * Per i casi in cui si è già in possesso del modello (recuperato senza
     * scope, o passato a un job) e si vuole fallire invece di procedere.
     */
    public function assertBelongsToTenant(string $tenantId): void
    {
        if ((string) $this->getAttribute('tenant_id') !== $tenantId) {
            throw new RuntimeException(sprintf(
                '%s #%s appartiene allo studio «%s», non a «%s».',
                class_basename($this),
                (string) $this->getKey(),
                (string) $this->getAttribute('tenant_id'),
                $tenantId
            ));
        }
    }
}
