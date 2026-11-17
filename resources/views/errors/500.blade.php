@extends('errors.layout')

@section('code', 'Errore del server')
@section('title', 'Qualcosa non ha funzionato')

@section('message')
    {{--
        Nessun dettaglio tecnico, e si dice che l'errore è stato registrato:
        senza, chi lo incontra non sa se vale la pena segnalarlo.
    --}}
    <p>
        L'operazione non è andata a buon fine. L'errore è stato registrato e
        verrà guardato: se stavi salvando qualcosa, controlla se è stato
        registrato prima di rifarlo.
    </p>
@endsection
