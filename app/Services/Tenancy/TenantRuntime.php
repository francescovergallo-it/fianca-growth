<?php

namespace App\Services\Tenancy;

use App\Services\Settings\SettingsApplier;
use App\Services\Settings\SettingsManager;

/**
 * Esegue un blocco di codice **come** uno studio: dati e configurazione.
 *
 * `TenantContext::runAs()` vincola le query. Non basta: le impostazioni per
 * studio — mittente delle email, token Notion, Drive condiviso — vengono
 * riversate nella configurazione una volta sola all'avvio della richiesta, e
 * in un job non c'è nessuna richiesta.
 *
 * Il guasto che evita
 * -------------------
 * Senza questo passaggio, un job che sincronizza su Notion i dati dello studio
 * B userebbe il **token dello studio A** (o quello di piattaforma): le pagine
 * finirebbero nello spazio di lavoro sbagliato. Non è un errore che solleva —
 * la chiamata va a buon fine — e lo si scopre quando un cliente trova i propri
 * dati nel Notion di un altro.
 *
 * Perché un servizio a parte e non dentro TenantContext: le impostazioni
 * dipendono dal tenant corrente per risolversi, quindi far dipendere il
 * contesto dalle impostazioni chiuderebbe un anello.
 */
class TenantRuntime
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly SettingsManager $settings,
        private readonly SettingsApplier $applier,
    ) {}

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function forTenant(string $tenantId, callable $callback): mixed
    {
        try {
            return $this->context->runAs($tenantId, function () use ($callback): mixed {
                // La cache delle impostazioni è per studio, ma la configurazione
                // a runtime è una sola: va riscritta entrando e uscendo.
                $this->settings->flush();
                $this->applier->apply();

                return $callback();
            });
        } finally {
            // Fuori da `runAs()`: dentro, lo studio sarebbe ancora quello
            // appena lasciato e la sua configurazione resterebbe accesa.
            $this->settings->flush();
            $this->applier->apply();
        }
    }
}
