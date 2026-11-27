<!DOCTYPE html>
<html lang="it">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Dichiarazione liberatoria — facsimile</title>
    <style>
        @page { margin: 38px 34px 46px 34px; }
        * { box-sizing: border-box; }
        body {
            font-family: DejaVu Sans, Arial, Helvetica, sans-serif;
            font-size: 9.5pt;
            color: #111827;
            line-height: 1.5;
        }
        h1 { font-size: 14pt; margin: 0 0 4px; color: #1f3864; }
        .meta { font-size: 8.5pt; color: #4b5563; margin-bottom: 12px; }
        .facsimile {
            padding: 6px 10px;
            margin-bottom: 12px;
            background: #eef2ff;
            border: 1px solid #c7d2fe;
            font-size: 8.5pt;
            color: #3730a3;
        }
        .open {
            margin: 10px 0;
            padding: 8px 10px;
            background: #fffbeb;
            border: 1px solid #fde68a;
            font-size: 8.5pt;
            color: #92400e;
        }
        table { width: 100%; border-collapse: collapse; margin: 8px 0; }
        th, td { padding: 5px 6px; border-bottom: 1px solid #e5e7eb; text-align: left; vertical-align: top; }
        th { background: #f3f4f6; font-size: 8pt; text-transform: uppercase; color: #4b5563; }
        td.amount { text-align: right; white-space: nowrap; }
        .text p { margin: 0 0 8px; text-align: justify; }
        .blank { display: inline-block; min-width: 180px; border-bottom: 1px solid #9ca3af; }
        .signatures { margin-top: 34px; width: 100%; }
        .signatures td { width: 50%; padding-top: 30px; font-size: 8.5pt; color: #4b5563; border: none; }
        .line { border-top: 1px solid #9ca3af; padding-top: 4px; }
    </style>
</head>
<body>

@include('partials.company-header')

{{--
    È un FACSIMILE, e lo dice in testa al foglio.

    Il documento che conta è quello che il fornitore firma e rimanda: questo
    serve a fargli trovare i dati già scritti. Un facsimile senza la scritta
    potrebbe essere scambiato per la liberatoria vera, e il dossier sembrerebbe
    completo con un documento preparato da noi.
--}}
<div class="facsimile">
    FACSIMILE da compilare su carta intestata del fornitore, firmare e rimandare.
    @if(! $template)
        Testo di cortesia: se l'Avviso prevede un modello proprio, va usato quello.
    @endif
</div>

<h1>Dichiarazione liberatoria del fornitore</h1>
<p class="meta">
    Spett.le <strong>{{ $company['name'] ?? '—' }}</strong>
    @if(! empty($company['vat_number'])) — P.IVA {{ $company['vat_number'] }}@endif
    <br>Acquisto: {{ $procurement['description'] }}
</p>

@if(! empty($missing))
    <div class="open">
        <strong>Dati da completare prima dell'invio:</strong>
        <ul>
            @foreach($missing as $m)
                <li>{{ $m }}</li>
            @endforeach
        </ul>
    </div>
@endif

<div class="text">
    @if($template)
        {!! nl2br(e($template)) !!}
    @else
        <p>
            Il sottoscritto <span class="blank">&nbsp;</span>, in qualità di legale
            rappresentante di <strong>{{ $supplier['name'] ?? '________________' }}</strong>
            @if(! empty($supplier['vat_number'])) (P.IVA {{ $supplier['vat_number'] }})@endif,
        </p>
        <p>
            <strong>dichiara</strong> di aver ricevuto da {{ $company['name'] ?? '________________' }}
            il pagamento delle fatture sotto elencate, per gli importi e con le modalità
            indicati, e di non avere null'altro a pretendere per le forniture a cui si
            riferiscono.
        </p>
    @endif
</div>

<table>
    <thead>
        <tr>
            <th>Fattura</th>
            <th>Data</th>
            <th class="amount">Totale</th>
            <th>Pagamenti</th>
        </tr>
    </thead>
    <tbody>
        @forelse($invoices as $f)
            <tr>
                <td>{{ $f['number'] ?: '—' }}</td>
                <td>{{ $f['date'] ?: '—' }}</td>
                <td class="amount">{{ number_format($f['total_amount'], 2, ',', '.') }} €</td>
                <td>
                    @forelse($f['payments'] as $p)
                        {{ $p['paid_at'] }} — {{ number_format($p['amount'], 2, ',', '.') }} €
                        @if($p['reference']) (rif. {{ $p['reference'] }})@endif<br>
                    @empty
                        <em>nessun pagamento registrato</em>
                    @endforelse
                </td>
            </tr>
        @empty
            <tr><td colspan="4"><em>Nessuna fattura registrata.</em></td></tr>
        @endforelse
    </tbody>
</table>

<table class="signatures">
    <tr>
        <td><div class="line">Luogo e data</div></td>
        <td><div class="line">Timbro e firma del fornitore</div></td>
    </tr>
</table>

</body>
</html>
