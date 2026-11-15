<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Punto unico da cui si decide come verificare i certificati TLS.
 *
 * Regole:
 * 1. se è configurato un CA bundle (FIANCA_CA_BUNDLE) e il file esiste, si
 *    usa quello: la verifica resta attiva ed è la risposta corretta al
 *    problema Windows, invece di disattivarla (vedi docs/WINDOWS_TLS.md);
 * 2. il default è `true`: prima, con la variabile non impostata, in ambiente
 *    local la verifica veniva spenta da sola;
 * 3. in produzione un `false` esplicito viene ignorato e forzato a `true`,
 *    con un warning nel log.
 *
 * Il valore restituito va passato a Guzzle (o a Http::withOptions) come
 * opzione `verify`: Guzzle accetta true, false o il percorso del CA bundle.
 */
class TlsVerification
{
    /**
     * Servizi già segnalati nel log, per non ripetere il warning a ogni
     * chiamata HTTP della stessa richiesta.
     *
     * @var array<string, true>
     */
    private static array $warned = [];

    /**
     * @param  string  $service  Chiave in config/services.php (es. 'gemini').
     */
    public static function for(string $service): bool|string
    {
        $bundle = config('fianca.ca_bundle');

        if (is_string($bundle) && $bundle !== '') {
            $path = self::absolutePath($bundle);

            if (is_file($path)) {
                return $path;
            }

            self::warnOnce(
                'ca-bundle',
                "FIANCA_CA_BUNDLE punta a un file che non esiste ({$path}): ignorato."
            );
        }

        $configured = config("services.{$service}.ssl_verify");

        // Non impostata: verifica attiva.
        if ($configured === null || $configured === '') {
            return true;
        }

        $verify = filter_var($configured, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;

        if ($verify) {
            return true;
        }

        if (app()->environment('production')) {
            self::warnOnce(
                $service,
                "Verifica TLS disattivata in configurazione per '{$service}': "
                .'ignorata perché siamo in produzione. Rimuovi la variabile '
                .'*_SSL_VERIFY dal .env di produzione.'
            );

            return true;
        }

        self::warnOnce(
            $service,
            "Verifica TLS disattivata per '{$service}'. Ammesso solo fuori produzione: "
            .'la soluzione corretta è FIANCA_CA_BUNDLE, vedi docs/WINDOWS_TLS.md.'
        );

        return false;
    }

    /**
     * Opzioni HTTP condivise, così che anche il client google/apiclient usi
     * la stessa verifica (e lo stesso CA bundle) delle chiamate dirette.
     *
     * @return array<string, mixed>
     */
    public static function guzzleOptions(string $service): array
    {
        return ['verify' => self::for($service)];
    }

    public static function resetWarnings(): void
    {
        self::$warned = [];
    }

    private static function absolutePath(string $path): string
    {
        if (str_starts_with($path, DIRECTORY_SEPARATOR) || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1) {
            return $path;
        }

        return base_path($path);
    }

    private static function warnOnce(string $key, string $message): void
    {
        if (isset(self::$warned[$key])) {
            return;
        }

        self::$warned[$key] = true;

        Log::warning('[TLS] '.$message);
    }
}
