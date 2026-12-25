{{--
    Riepilogo giornaliero degli avvisi.

    Gli avvisi bloccanti vengono per primi: se la mail viene letta per metà,
    deve essere la metà che conta.
--}}
<x-mail::message>
# Ciao {{ $recipientName }}

Ecco gli avvisi aperti sui clienti che segui.

@foreach($groups as $companyName => $alerts)
## {{ $companyName }}

@foreach($alerts->sortByDesc(fn ($alert) => $alert->severity->blocksProgress()) as $alert)
- **{{ $alert->type->label() }}**@if($alert->severity->blocksProgress()) · da sbloccare @endif
{{ $alert->staff_message }}
@if($alert->due_date)
  _Scadenza: {{ $alert->due_date->format('d/m/Y') }}{{ $alert->isOverdue() ? ' — già passata' : '' }}_
@endif
@endforeach

@endforeach

<x-mail::button :url="route('alerts.index')">
Apri gli avvisi
</x-mail::button>

Questa email elenca solo il nome dell'azienda e il testo dell'avviso. Importi,
documenti e dettagli restano in piattaforma, dove l'accesso viene registrato.

@include('partials.software-footer')
</x-mail::message>
