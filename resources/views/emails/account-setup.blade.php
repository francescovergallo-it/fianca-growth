@include('partials.company-header')

<p>Buongiorno {{ $name }},</p>

@if($welcome)
<p>
    {{ $sentByName }} ti ha creato un accesso a {{ config('app.name') }}@if($roleLabel) con il profilo <strong>{{ $roleLabel }}</strong>@endif.
    Per entrare scegli la tua password da questo link:
</p>
@else
<p>
    {{ $sentByName }} ti ha mandato il link per scegliere una nuova password
    per {{ config('app.name') }}:
</p>
@endif

<p>
    <a href="{{ $url }}">Scegli la password</a>
</p>

<p>
    Il link vale {{ $hours }} ore e si usa una volta sola. La password la
    scegli tu: nessuno dello studio la conosce. Se il link scade, chiedi allo
    studio di mandarne un altro.
</p>

<p>
    Se non ti aspettavi questa email puoi ignorarla: senza usare il link non
    cambia niente.
</p>

<p>Cordiali saluti.</p>
