@include('partials.company-header')

<p>Buongiorno,</p>

<p>
    per la rendicontazione di un finanziamento ottenuto da
    <strong>{{ $companyName ?? 'un vostro cliente' }}</strong> ci serve la vostra
    dichiarazione liberatoria relativa a: <strong>{{ $procurementDescription }}</strong>.
</p>

<p>
    In allegato trovate un facsimile con i dati delle fatture e dei pagamenti già
    compilati. Vi chiediamo di riportarlo sulla vostra carta intestata,
    controllare i dati, firmarlo e caricarlo da questo link:
</p>

<p>
    <a href="{{ $uploadUrl }}">Carica la dichiarazione firmata</a>
</p>

<p>
    @if($expiresAt)
        Il link è valido fino al <strong>{{ $expiresAt->format('d/m/Y') }}</strong> e
        si può usare una sola volta.
    @else
        Il link si può usare una sola volta.
    @endif
    Se qualche dato del facsimile non corrisponde ai vostri registri, non firmatelo:
    rispondete a questa email e lo correggiamo.
</p>

<p>Grazie, cordiali saluti.</p>
