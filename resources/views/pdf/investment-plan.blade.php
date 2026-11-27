<!DOCTYPE html>
<html lang="it">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Piano investimenti — {{ $application['code'] }}</title>
    <style>
        @page { margin: 38px 34px 46px 34px; }
        * { box-sizing: border-box; }
        body {
            font-family: DejaVu Sans, Arial, Helvetica, sans-serif;
            font-size: 9.5pt;
            color: #111827;
            line-height: 1.35;
        }
        h1 { font-size: 15pt; margin: 0 0 2px; color: #1f3864; }
        h2 { font-size: 11pt; margin: 16px 0 6px; color: #1f3864; }
        .meta { font-size: 8.5pt; color: #4b5563; margin-bottom: 12px; }
        .meta strong { color: #111827; }
        table.plan { width: 100%; border-collapse: collapse; margin-top: 4px; }
        table.plan th {
            background: #f3f4f6;
            text-align: left;
            font-size: 8pt;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            color: #4b5563;
            padding: 5px 6px;
            border-bottom: 1px solid #d1d5db;
        }
        table.plan td {
            padding: 5px 6px;
            border-bottom: 1px solid #e5e7eb;
            vertical-align: top;
        }
        td.amount, th.amount { text-align: right; white-space: nowrap; }
        tr.chapter td {
            background: #eef2ff;
            font-weight: bold;
            color: #1f3864;
            border-bottom: 1px solid #c7d2fe;
        }
        tr.total td {
            font-weight: bold;
            border-top: 2px solid #1f3864;
            border-bottom: none;
            padding-top: 7px;
        }
        .note {
            margin-top: 14px;
            padding: 8px 10px;
            background: #fffbeb;
            border: 1px solid #fde68a;
            font-size: 8pt;
            color: #92400e;
        }
        .muted { color: #6b7280; font-size: 8pt; }
    </style>
</head>
<body>

@include('partials.company-header')

<h1>Piano degli investimenti</h1>
<p class="meta">
    <strong>{{ $application['client_name'] }}</strong><br>
    Pratica {{ $application['code'] }}@if($application['program_name']) — {{ $application['program_name'] }}@endif<br>
    Versione {{ $version['number'] }} ({{ $version['kind_label'] }}){{ $version['is_draft'] ? ' — BOZZA' : '' }},
    {{ $version['effective_from'] }}
    @if($version['source_label'])
        <span class="muted">· {{ $version['source_label'] }}</span>
    @endif
</p>

@foreach($chapters as $chapter)
    <table class="plan">
        <tr class="chapter">
            <td colspan="3">{{ $chapter['name'] }}</td>
            <td class="amount">{{ $chapter['total_formatted'] }}</td>
        </tr>
        <tr>
            <th style="width:45%">Descrizione</th>
            <th style="width:22%">Fornitore</th>
            <th style="width:15%">Preventivo</th>
            <th class="amount" style="width:18%">Importo</th>
        </tr>
        @foreach($chapter['items'] as $item)
            <tr>
                <td>
                    {{ $item['description'] }}
                    @if($item['notes'])
                        <div class="muted">{{ $item['notes'] }}</div>
                    @endif
                </td>
                <td>{{ $item['supplier'] ?: '—' }}</td>
                <td>{{ $item['quote_reference'] ?: '—' }}</td>
                <td class="amount">{{ $item['amount_formatted'] }}</td>
            </tr>
        @endforeach
    </table>
@endforeach

<table class="plan">
    <tr class="total">
        <td colspan="3">Totale investimento previsto</td>
        <td class="amount">{{ $totals['investment_formatted'] }}</td>
    </tr>
    @if($totals['requested_aid_formatted'])
        <tr class="total">
            <td colspan="3">Contributo richiesto</td>
            <td class="amount">{{ $totals['requested_aid_formatted'] }}</td>
        </tr>
    @endif
</table>

{{--
    L'avviso c'è quando serve, non sempre.
    Un documento con un disclaimer fisso in fondo insegna a non leggerlo: qui
    compare solo se il piano è una bozza, cioè se i numeri possono cambiare.
--}}
@if($version['is_draft'])
    <p class="note">
        Questa è una <strong>bozza</strong>: i dati non sono ancora stati confermati
        e possono cambiare. Non va usata come documento definitivo.
    </p>
@endif

{{--
    Timbro e firma del cliente: solo quando un operatore autorizzato li ha
    applicati, con conferma, in base a una delega in vigore. Il riquadro dice
    in base a quale delega: un timbro senza riferimento sembrerebbe apposto
    dal cliente di persona.
--}}
@if(! empty($clientMarks))
    <table style="width:100%; margin-top:22px;">
        <tr>
            <td style="width:50%; vertical-align:bottom;">
                @if(! empty($clientMarks['timbro']))
                    <img src="{{ $clientMarks['timbro'] }}" alt="Timbro" style="max-height:80px; max-width:180px;">
                @endif
            </td>
            <td style="width:50%; vertical-align:bottom; text-align:right;">
                @if(! empty($clientMarks['firma']))
                    <img src="{{ $clientMarks['firma'] }}" alt="Firma" style="max-height:60px; max-width:200px;">
                @endif
            </td>
        </tr>
    </table>
    <p class="muted" style="margin-top:4px;">
        Timbro e firma apposti da {{ $clientMarks['applied_by'] }} il {{ $clientMarks['applied_at'] }},
        in base alla delega di {{ $clientMarks['grantor'] }} (registro deleghe n. {{ $clientMarks['delegation_id'] }}).
    </p>
@endif

<p class="muted" style="margin-top:12px;">
    Documento generato il {{ $generatedAt }}@if($generatedBy) da {{ $generatedBy }}@endif.
</p>

@include('partials.software-footer')

</body>
</html>
