<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Multi-tenant soft, disattivabile da configurazione.
 *
 * Con `fianca.tenancy_enforced = false` (default, un solo studio) il trait non
 * aggiunge nessun filtro e si limita a valorizzare `tenant_id` alla creazione.
 * Accendendo il flag, tutte le query dei modelli che usano il trait vengono
 * filtrate sul tenant corrente.
 */
trait BelongsToTenant
{
    /**
     * Tenant risolto una sola volta per richiesta, per utente.
     * La risoluzione usa query raw: passare dai modelli Eloquent
     * farebbe rientrare il global scope in ricorsione.
     *
     * @var array<string, string>
     */
    protected static array $resolvedTenantIds = [];

    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $query): void {
            if (! config('fianca.tenancy_enforced')) {
                return;
            }

            $query->where(
                $query->getModel()->getTable().'.tenant_id',
                static::currentTenantId()
            );
        });

        static::creating(function (Model $model): void {
            if (blank($model->getAttribute('tenant_id'))) {
                $model->setAttribute('tenant_id', static::currentTenantId());
            }
        });
    }

    public static function currentTenantId(): string
    {
        $default = (string) config('fianca.default_tenant', 'default');
        $userId = auth()->id();

        if ($userId === null) {
            return $default;
        }

        $cacheKey = (string) $userId;

        if (array_key_exists($cacheKey, static::$resolvedTenantIds)) {
            return static::$resolvedTenantIds[$cacheKey];
        }

        // Lo staff eredita il tenant dello studio (unico finché il flag è spento),
        // l'utente cliente quello della propria azienda.
        $tenantId = DB::table('users')
            ->leftJoin('clients', 'clients.id', '=', 'users.client_id')
            ->where('users.id', $userId)
            ->value('clients.tenant_id');

        return static::$resolvedTenantIds[$cacheKey] = filled($tenantId)
            ? (string) $tenantId
            : $default;
    }

    public static function flushResolvedTenantIds(): void
    {
        static::$resolvedTenantIds = [];
    }

    /**
     * Query senza filtro tenant, per comandi di manutenzione e migrazioni dati.
     */
    public static function withoutTenancy(): Builder
    {
        return static::query()->withoutGlobalScope('tenant');
    }
}
