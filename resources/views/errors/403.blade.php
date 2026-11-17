@extends('errors.layout')

@section('code', 'Errore 403')
@section('title', 'Questa pagina non è per te')

@section('message')
    {{--
        «Non è per te», non «accesso negato»: il tono conta, perché il caso
        più frequente non è un tentativo di intrusione ma un link vecchio o
        un ruolo cambiato.

        Non si dice COSA ci sarebbe dietro: confermare che quella risorsa
        esiste è già un'informazione.
    --}}
    <p>
        Il tuo profilo non ha accesso a questa pagina. Può capitare con un link
        salvato tempo fa o se il tuo ruolo è cambiato.
    </p>
@endsection
