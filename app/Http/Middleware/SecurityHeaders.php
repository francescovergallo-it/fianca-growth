<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header di sicurezza su ogni risposta.
 *
 * Tre livelli, con prudenza diversa, e la differenza è voluta.
 *
 * **Sempre attivi**: `X-Content-Type-Options`, `X-Frame-Options`,
 * `Referrer-Policy`, `Permissions-Policy`. Non possono rompere niente: non
 * dicono al browser cosa caricare, gli dicono cosa non fare con quello che
 * ha già.
 *
 * **HSTS solo su HTTPS.** Su HTTP il browser lo ignorerebbe, ma mandarlo
 * comunque sarebbe un modo di non accorgersi che il sito sta rispondendo in
 * chiaro.
 *
 * **CSP disattivata per default.** Una CSP sbagliata non degrada, rompe: la
 * pagina resta bianca. Il percorso previsto è `report_only` prima, enforcing
 * dopo — saltare il primo passo significa scoprire in produzione quale
 * risorsa mancava, davanti a un cliente.
 *
 * Il **nonce** è per richiesta e finisce nella vista: `@routes` di Ziggy
 * emette uno script inline, e senza nonce servirebbe `'unsafe-inline'`, che
 * annulla quasi tutto il valore della CSP.
 */
class SecurityHeaders
{
    /**
     * Chiave con cui il nonce viaggia nel container.
     *
     * La vista lo legge da qui, non da una variabile globale: un nonce
     * riusato fra due richieste non è un nonce.
     */
    public const NONCE_KEY = 'security.csp_nonce';

    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Str::random(24);

        app()->instance(self::NONCE_KEY, $nonce);

        $response = $next($request);

        $this->applyAlwaysOn($response);
        $this->applyHsts($request, $response);
        $this->applyCsp($request, $response, $nonce);

        return $response;
    }

    /**
     * Header che non possono rompere nulla.
     */
    private function applyAlwaysOn(Response $response): void
    {
        $headers = config('security.headers', []);

        // Impedisce al browser di indovinare il tipo di un file: un
        // documento caricato dal cliente non deve poter essere interpretato
        // come HTML perché il contenuto "sembra" HTML.
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        if (filled($headers['frame_options'] ?? null)) {
            $response->headers->set('X-Frame-Options', (string) $headers['frame_options']);
        }

        if (filled($headers['referrer_policy'] ?? null)) {
            $response->headers->set('Referrer-Policy', (string) $headers['referrer_policy']);
        }

        if (filled($headers['permissions_policy'] ?? null)) {
            $response->headers->set('Permissions-Policy', (string) $headers['permissions_policy']);
        }
    }

    private function applyHsts(Request $request, Response $response): void
    {
        if (! config('security.hsts.enabled', true) || ! $request->secure()) {
            return;
        }

        $value = 'max-age='.(int) config('security.hsts.max_age', 31536000);

        if (config('security.hsts.include_subdomains', true)) {
            $value .= '; includeSubDomains';
        }

        /*
         * `preload` non si attiva per distrazione: mette il dominio in un
         * elenco compilato dentro i browser, e togliersi da quell'elenco
         * richiede mesi. Default off.
         */
        if (config('security.hsts.preload', false)) {
            $value .= '; preload';
        }

        $response->headers->set('Strict-Transport-Security', $value);
    }

    private function applyCsp(Request $request, Response $response, string $nonce): void
    {
        if (! config('security.csp.enabled', false)) {
            return;
        }

        // Una risposta che porta già la propria CSP la tiene: certe risposte
        // (un SVG servito in linea) si proteggono con una policy più stretta
        // di quella generale, e la policy di pagina la annullerebbe.
        if ($response->headers->has('Content-Security-Policy')) {
            return;
        }

        $header = config('security.csp.report_only', true)
            ? 'Content-Security-Policy-Report-Only'
            : 'Content-Security-Policy';

        $response->headers->set($header, $this->policy($request, $nonce));
    }

    /**
     * La policy.
     *
     * `default-src 'self'` e poi le eccezioni necessarie, non il contrario:
     * una lista di divieti lascia aperto tutto ciò che nessuno ha pensato di
     * vietare.
     */
    private function policy(Request $request, string $nonce): string
    {
        $extra = fn (string $key): string => trim((string) config('security.csp.'.$key, ''));

        $directives = [
            "default-src 'self'",

            // Gli asset compilati sono file esterni; il nonce serve a
            // @routes di Ziggy, che è inline.
            "script-src 'self' 'nonce-{$nonce}'",

            // `unsafe-inline` sugli stili: Tailwind compilato non ne ha
            // bisogno, ma i componenti Vue impostano `style` inline sugli
            // elementi (le barre di avanzamento del cruscotto e della
            // bussola). Toglierlo richiederebbe di riscriverle con classi
            // calcolate, e lo stile inline non esegue codice.
            trim("style-src 'self' 'unsafe-inline' ".$extra('style_src_extra')),

            trim("font-src 'self' data: ".$extra('font_src_extra')),
            trim("img-src 'self' data: blob: ".$extra('img_src_extra')),
            trim("connect-src 'self' ".$extra('connect_src_extra')),

            // Niente plugin, niente <base> dirottabile.
            "object-src 'none'",
            "base-uri 'self'",

            // I form non postano verso l'esterno: un form che esce dal sito
            // è un furto di credenziali.
            "form-action 'self'",

            // Equivalente moderno di X-Frame-Options.
            'frame-ancestors '.(
                config('security.headers.frame_options') === 'DENY' ? "'none'" : "'self'"
            ),
        ];

        if ($request->secure()) {
            // Blocca le risorse in chiaro dentro una pagina https.
            $directives[] = 'upgrade-insecure-requests';
        }

        if (filled(config('security.csp.report_uri'))) {
            $directives[] = 'report-uri '.config('security.csp.report_uri');
        }

        return implode('; ', $directives);
    }

    /**
     * Il nonce della richiesta corrente, per la vista.
     *
     * Restituisce stringa vuota quando il middleware non è passato (per
     * esempio in un test che renderizza una vista a mano): una vista non
     * deve rompersi perché manca un nonce.
     */
    public static function nonce(): string
    {
        return app()->bound(self::NONCE_KEY)
            ? (string) app(self::NONCE_KEY)
            : '';
    }
}
