<?php

namespace App\Services\Settings;

use App\Support\Settings\SettingsRegistry;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Riversa le impostazioni salvate a database nella configurazione a runtime.
 *
 * Viene eseguito una volta per richiesta, all'avvio dell'applicazione: da quel
 * momento `config('mail.mailers.smtp.host')` e simili restituiscono il valore
 * scelto dall'admin, e tutto il codice esistente continua a leggere la
 * configurazione come ha sempre fatto, senza sapere del pannello.
 *
 * Se qualcosa va storto (tabella assente durante le migration, APP_KEY
 * cambiata) l'applicazione parte comunque con i valori del .env.
 */
class SettingsApplier
{
    /**
     * I valori di partenza delle voci che abbiamo riscritto.
     *
     * Senza, passando da uno studio con un Drive suo a uno che non l'ha, il
     * secondo resterebbe con il Drive del primo: in un processo di coda, che
     * vive a lungo, i documenti finirebbero nel posto di un altro.
     *
     * @var array<string, mixed>
     */
    private array $original = [];

    public function __construct(private SettingsManager $settings) {}

    public function apply(): void
    {
        try {
            $this->applyDefinitions();
        } catch (Throwable $exception) {
            Log::warning('[Impostazioni] Impossibile applicare la configurazione salvata.', [
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function applyDefinitions(): void
    {
        foreach (SettingsRegistry::definitions() as $definition) {
            if ($definition->configPath === null) {
                continue;
            }

            // Solo le impostazioni davvero personalizzate sovrascrivono il
            // .env: così una tabella vuota non azzera la configurazione.
            if ($this->settings->rawValue($definition->key) === null) {
                if (array_key_exists($definition->configPath, $this->original)) {
                    Config::set($definition->configPath, $this->original[$definition->configPath]);
                    unset($this->original[$definition->configPath]);
                }

                continue;
            }

            if (! array_key_exists($definition->configPath, $this->original)) {
                $this->original[$definition->configPath] = config($definition->configPath);
            }

            Config::set($definition->configPath, $this->settings->get($definition->key));
        }

        $this->syncMailerAliases();
    }

    /**
     * Il mailer SMTP di Laravel deriva alcuni valori da chiavi diverse:
     * allineiamole per non lasciare incoerenze fra pannello e invio reale.
     */
    private function syncMailerAliases(): void
    {
        $scheme = config('mail.mailers.smtp.scheme');

        if (filled($scheme)) {
            // `url` prevarrebbe su host/porta/schema: va azzerata, altrimenti
            // le impostazioni del pannello verrebbero ignorate.
            Config::set('mail.mailers.smtp.url', null);
        }

        $fromAddress = config('mail.from.address');

        if (filled($fromAddress) && blank(config('mail.from.name'))) {
            Config::set('mail.from.name', config('app.name'));
        }
    }
}
