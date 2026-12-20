{{--
    Riepilogo giornaliero per il cliente.

    Prima cosa che si legge: cosa serve da lui. Gli aggiornamenti vengono
    dopo, perché sono la parte che rassicura e non quella che serve.

    Nessun importo e nessun dettaglio di pratica: solo titolo e testo delle
    notifiche, che sono già scritti per il cliente. Il resto sta in
    piattaforma, dove l'accesso viene registrato.
--}}
<x-mail::message>
# Buongiorno

@if($azioni->isNotEmpty())
## Serve qualcosa da voi

@foreach($azioni as $notification)
- **{{ $notification->title }}**@isset($companyNames[$notification->client_id]) ({{ $companyNames[$notification->client_id] }})@endisset
{{ $notification->body }}
@endforeach

@endif
@if($aggiornamenti->isNotEmpty())
## Aggiornamenti

@foreach($aggiornamenti as $notification)
- **{{ $notification->title }}**@isset($companyNames[$notification->client_id]) ({{ $companyNames[$notification->client_id] }})@endisset
{{ $notification->body }}
@endforeach

@endif
<x-mail::button :url="route('client-area.index')">
Apri l'area riservata
</x-mail::button>

Questa è l'unica email automatica che inviamo: un riepilogo al giorno, e solo
quando c'è qualcosa da dire. Potete disattivarla dal vostro profilo.

@include('partials.software-footer')
</x-mail::message>
