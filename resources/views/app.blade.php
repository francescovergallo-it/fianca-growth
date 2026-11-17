<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title inertia>{{ config('app.name', 'FIANCA Growth') }}</title>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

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
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
