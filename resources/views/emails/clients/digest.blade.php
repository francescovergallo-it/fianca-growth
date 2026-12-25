{{--
    Riepilogo giornaliero per il cliente: dice che c'è qualcosa, non che cosa.

    Un'email può finire sul telefono sbagliato: niente titoli, testi, nomi di
    pratiche o di aziende. Il contenuto si legge solo dopo l'accesso.
--}}
<x-mail::message>
# Buongiorno

@if($azioni === 1)
Nella vostra area riservata c'è **una cosa da fare**.
@elseif($azioni > 1)
Nella vostra area riservata ci sono **{{ $azioni }} cose da fare**.
@endif

@if($aggiornamenti === 1)
C'è {{ $azioni > 0 ? 'anche ' : '' }}**un aggiornamento** da leggere.
@elseif($aggiornamenti > 1)
Ci sono {{ $azioni > 0 ? 'anche ' : '' }}**{{ $aggiornamenti }} aggiornamenti** da leggere.
@endif

<x-mail::button :url="route('client-area.notifications.index')">
Apri l'area riservata
</x-mail::button>

Per riservatezza qui non scriviamo i dettagli: li trovate dopo l'accesso.

Inviamo un solo riepilogo al giorno, e solo quando c'è qualcosa da dire. Potete
disattivarlo dall'area riservata, alla voce Notifiche.

@include('partials.software-footer')
</x-mail::message>
