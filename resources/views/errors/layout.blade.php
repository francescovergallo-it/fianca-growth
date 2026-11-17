{{--
    Pagine di errore.

    Nessun dettaglio tecnico: niente stack trace, niente nome di classe,
    niente percorso di file. Un messaggio d'errore che rivela la struttura
    interna aiuta chi cerca una via d'ingresso e non aiuta chi sta
    lavorando.

    Niente Inertia e niente Vue: una pagina di errore deve rendersi anche
    quando il manifest degli asset non c'e' o il server applicativo e' in
    difficolta'. HTML e CSS inline, nessuna dipendenza.
--}}
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') — {{ config('fianca.product.name', 'FIANCA Growth') }}</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
            background: #f9fafb;
            color: #111827;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            line-height: 1.5;
        }
        .box {
            max-width: 32rem;
            width: 100%;
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 0.75rem;
            padding: 2rem;
        }
        .code {
            font-size: 0.75rem;
            font-weight: 600;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: #6b7280;
        }
        h1 { margin: 0.5rem 0 0; font-size: 1.375rem; }
        p { margin: 0.75rem 0 0; color: #374151; }
        .actions { margin-top: 1.5rem; display: flex; flex-wrap: wrap; gap: 0.75rem; }
        a.button {
            display: inline-block;
            padding: 0.625rem 1rem;
            border-radius: 0.5rem;
            background: #4f46e5;
            color: #fff;
            text-decoration: none;
            font-weight: 600;
            font-size: 0.875rem;
        }
        a.link { color: #4f46e5; font-size: 0.875rem; align-self: center; }
        .footer { margin-top: 1.5rem; font-size: 0.75rem; color: #6b7280; }
    </style>
</head>
<body>
    <main class="box">
        <p class="code">@yield('code')</p>
        <h1>@yield('title')</h1>

        @yield('message')

        <div class="actions">
            <a class="button" href="{{ url('/') }}">Torna all'inizio</a>
            @auth
                <a class="link" href="{{ route('logout') }}"
                   onclick="event.preventDefault(); document.getElementById('logout-form').submit();">
                    Esci
                </a>
                <form id="logout-form" method="POST" action="{{ route('logout') }}" style="display:none">
                    @csrf
                </form>
            @endauth
        </div>

        @if(filled(config('owner_company.email')))
            <p class="footer">
                Se il problema si ripete, scrivi a
                <a href="mailto:{{ config('owner_company.email') }}">{{ config('owner_company.email') }}</a>.
            </p>
        @endif
    </main>
</body>
</html>
