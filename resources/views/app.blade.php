<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title inertia>{{ config('app.name', 'FIANCA Growth') }}</title>

        {{--
            Brand FIANCA: caratteri ospitati da noi (Archivo, IBM Plex Sans e
            Mono, licenza SIL), niente servizi esterni: la CSP ammette solo
            font-src 'self', e un CDN di font vede l'indirizzo di ogni utente.
        --}}
        <link rel="stylesheet" href="/brand/fianca-font.css">
        <link rel="icon" type="image/svg+xml" href="/brand/logo/fianca-favicon.svg">
        <link rel="icon" type="image/png" sizes="64x64" href="/brand/logo/png/fianca-favicon-64.png">
        <link rel="apple-touch-icon" href="/brand/logo/png/fianca-favicon-256.png">
        <meta name="theme-color" content="#14263F">
        <meta property="og:image" content="/brand/social/fianca-og.png">

        {{--
            Il nonce serve a @routes (Ziggy), che emette uno script inline:
            senza, una CSP stretta richiederebbe 'unsafe-inline', che ne
            annulla quasi tutto il valore.

            Stringa vuota quando il middleware non e' passato: la vista non
            deve rompersi perche' manca un nonce.
        --}}
        @php($cspNonce = \App\Http\Middleware\SecurityHeaders::nonce())

        <!-- Scripts -->
        @routes(nonce: $cspNonce)
        @vite(['resources/js/app.js', "resources/js/Pages/{$page['component']}.vue"])
        @inertiaHead
    </head>
    <body class="bg-fianca-carta font-sans text-fianca-inchiostro antialiased">
        @inertia
    </body>
</html>
