@extends('errors.layout')

@section('code', 'Troppe richieste')
@section('title', 'Rallenta un momento')

@section('message')
    <p>
        Sono arrivate troppe richieste in poco tempo. Attendi un minuto e
        riprova.
    </p>
@endsection
