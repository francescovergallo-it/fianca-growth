@extends('errors.layout')

@section('code', 'Errore 404')
@section('title', 'Questa pagina non esiste')

@section('message')
    {{--
        Un 404 copre due casi che l'utente non deve distinguere: la pagina non
        c'è, oppure c'è e riguarda un'altra azienda. Il testo vale per
        entrambi, di proposito.
    --}}
    <p>
        L'indirizzo non corrisponde a niente, oppure riguarda qualcosa che non
        è fra i tuoi dati. Controlla il link.
    </p>
@endsection
