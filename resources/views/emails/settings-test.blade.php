@include('partials.company-header')

<p>Questa è un'email di prova inviata dall'Area Configurazioni di {{ config('app.name') }}.</p>

<p>Se la stai leggendo, l'invio tramite SMTP funziona.</p>

<p>
    <strong>Richiesta da:</strong> {{ $requestedBy }}<br>
    <strong>Server SMTP:</strong> {{ $host !== '' ? $host : 'non configurato' }}<br>
    <strong>Data e ora:</strong> {{ $sentAt }}
</p>

<p>Nessun dato di clienti è contenuto in questo messaggio.</p>
