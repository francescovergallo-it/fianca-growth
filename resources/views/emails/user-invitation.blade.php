@include('partials.company-header')

<p>Buongiorno,</p>

<p>
    {{ $invitedByName }} ti ha abilitato ad accedere a {{ config('app.name') }}
    @if($companyName)
        per l'azienda <strong>{{ $companyName }}</strong>
    @endif
    con il profilo <strong>{{ $roleLabel }}</strong>.
</p>

<p>
    Per completare l'attivazione imposta la tua password usando questo link:
</p>

<p>
    <a href="{{ $acceptUrl }}">Imposta la password e accedi</a>
</p>

<p>
    Il link è valido fino al <strong>{{ $expiresAt->format('d/m/Y \a\l\l\e H:i') }}</strong>
    e può essere usato una sola volta. Se scade, chiedi un nuovo invito.
</p>

<p>
    Se non hai richiesto questo accesso, ignora questa email: senza impostare
    la password non viene creato nessun profilo attivo.
</p>

<p>Cordiali saluti.</p>
