@extends('errors.layout')

@section('code', 'Sessione scaduta')
@section('title', 'La pagina è rimasta aperta troppo')

@section('message')
    {{--
        419 è il caso più frequente e il più frustrante: un form compilato a
        lungo e perso. Il testo dice cosa fare, non cosa è andato storto.
    --}}
    <p>
        Per sicurezza la sessione è scaduta. Entra di nuovo e ripeti
        l'operazione: se stavi compilando un modulo, i dati non sono stati
        salvati.
    </p>
@endsection
