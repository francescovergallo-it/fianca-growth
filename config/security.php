<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Header di sicurezza
    |--------------------------------------------------------------------------
    |
    | Applicati da App\Http\Middleware\SecurityHeaders a ogni risposta HTML.
    |
    */

    'headers' => [
        /*
         * X-Frame-Options e frame-ancestors.
         *
         * `DENY` e non `SAMEORIGIN`: la piattaforma non si incorpora in
         * nessun iframe, nemmeno proprio. Se un giorno servisse incorporarla
         * nell'hub FIANCA, questo e' il valore da cambiare — e va cambiato
         * qui, non aggiungendo un'eccezione in un controller.
         */
        'frame_options' => env('SECURITY_FRAME_OPTIONS', 'DENY'),

        /*
         * Referrer-Policy.
         *
         * `strict-origin-when-cross-origin` evita di far uscire il percorso
         * completo: un URL come /clients/42/documenti dice a un sito esterno
         * che il cliente 42 esiste e quante cartelle ha.
         */
        'referrer_policy' => env('SECURITY_REFERRER_POLICY', 'strict-origin-when-cross-origin'),

        /*
         * Permissions-Policy.
         *
         * La piattaforma non usa fotocamera, microfono, geolocalizzazione o
         * pagamenti. Negarli esplicitamente evita che una dipendenza
         * introdotta in futuro possa chiederli senza che nessuno lo noti.
         */
        'permissions_policy' => env(
            'SECURITY_PERMISSIONS_POLICY',
            'camera=(), microphone=(), geolocation=(), payment=(), usb=()'
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | HSTS
    |--------------------------------------------------------------------------
    |
    | Si manda SOLO su HTTPS: su HTTP il browser lo ignora, ma mandarlo
    | comunque e' un modo di non accorgersi che il sito sta rispondendo in
    | chiaro.
    |
    | `max_age` a un anno e `preload` disattivato per default: la preload list
    | e' una decisione difficile da revocare (il dominio resta in un elenco
    | compilato nei browser), e non la si prende per distrazione.
    |
    */

    'hsts' => [
        'enabled' => (bool) env('SECURITY_HSTS_ENABLED', true),
        'max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),
        'include_subdomains' => (bool) env('SECURITY_HSTS_INCLUDE_SUBDOMAINS', true),
        'preload' => (bool) env('SECURITY_HSTS_PRELOAD', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Content Security Policy
    |--------------------------------------------------------------------------
    |
    | **Disattivata per default**, e non per pigrizia: una CSP sbagliata non
    | degrada, rompe. In sviluppo il server Vite serve moduli inline e apre un
    | WebSocket, quindi una policy stretta renderebbe la pagina bianca.
    |
    | Il percorso previsto per la produzione e' in due passi:
    |
    |   1. SECURITY_CSP_ENABLED=true con SECURITY_CSP_REPORT_ONLY=true
    |      → il browser segnala le violazioni e NON blocca niente. Si guardano
    |        i report per qualche giorno.
    |   2. SECURITY_CSP_REPORT_ONLY=false
    |      → la policy entra in vigore.
    |
    | Saltare il primo passo significa scoprire in produzione quale risorsa
    | mancava, con la pagina bianca davanti a un cliente.
    |
    | `script-src` usa un **nonce** per richiesta, perche' @routes (Ziggy)
    | emette uno script inline: senza nonce servirebbe 'unsafe-inline', che
    | annulla quasi tutto il valore della CSP.
    |
    */

    'csp' => [
        'enabled' => (bool) env('SECURITY_CSP_ENABLED', false),
        'report_only' => (bool) env('SECURITY_CSP_REPORT_ONLY', true),

        // Dove il browser manda le violazioni. Vuoto = nessun report.
        'report_uri' => env('SECURITY_CSP_REPORT_URI'),

        /*
         * Origini aggiuntive, separate da spazio.
         *
         * Servono per i font (fonts.bunny.net) e per eventuali CDN. Non si
         * mettono nel codice perche' cambiano con l'infrastruttura: in un
         * deploy senza font esterni questa lista e' vuota.
         */
        'style_src_extra' => env('SECURITY_CSP_STYLE_SRC', 'https://fonts.bunny.net'),
        'font_src_extra' => env('SECURITY_CSP_FONT_SRC', 'https://fonts.bunny.net'),
        'img_src_extra' => env('SECURITY_CSP_IMG_SRC', ''),
        'connect_src_extra' => env('SECURITY_CSP_CONNECT_SRC', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTPS
    |--------------------------------------------------------------------------
    |
    | Quando attivo, tutti gli URL generati usano https anche se la richiesta
    | arriva in chiaro dal reverse proxy. Senza, dietro un proxy che termina
    | il TLS i link assoluti nelle email escono in http.
    |
    | Default: attivo quando APP_URL comincia con https. Si puo' forzare con
    | SECURITY_FORCE_HTTPS, perche' in un ambiente di staging dietro proxy
    | APP_URL puo' essere diverso da quello che vede il browser.
    |
    */

    'force_https' => env('SECURITY_FORCE_HTTPS'),

    /*
     * Proxy di cui fidarsi per X-Forwarded-*.
     *
     * `null` = nessuno (default sicuro): dietro un reverse proxy va impostato,
     * altrimenti Laravel vede l'IP del proxy come IP del client e il rate
     * limit per IP diventa un rate limit globale.
     *
     * In produzione si indica l'IP del proxy, non `*`. `*` significa fidarsi
     * di qualunque mittente che dichiari un X-Forwarded-For, cioe' permettere
     * a chiunque di falsificare il proprio IP.
     */
    'trusted_proxies' => env('SECURITY_TRUSTED_PROXIES'),

];
