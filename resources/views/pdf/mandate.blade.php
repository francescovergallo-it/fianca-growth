<!DOCTYPE html>
<html lang="it">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Mandato professionale {{ $mandate['code'] }}</title>
    <style>
        @page { margin: 38px 34px 46px 34px; }
        * { box-sizing: border-box; }
        body {
            font-family: DejaVu Sans, Arial, Helvetica, sans-serif;
            font-size: 9.5pt;
            color: #111827;
            line-height: 1.45;
        }
        h1 { font-size: 15pt; margin: 0 0 2px; color: #1f3864; }
        h2 { font-size: 10.5pt; margin: 14px 0 4px; color: #1f3864; }
        .meta { font-size: 8.5pt; color: #4b5563; margin-bottom: 10px; }
        table.terms { width: 100%; border-collapse: collapse; margin-top: 6px; }
        table.terms th, table.terms td {
            padding: 5px 6px;
            border-bottom: 1px solid #e5e7eb;
            text-align: left;
            vertical-align: top;
        }
        table.terms th {
            background: #f3f4f6;
            font-size: 8pt;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            color: #4b5563;
        }
        td.amount { text-align: right; white-space: nowrap; }
        .clause { margin-top: 10px; }
        .clause p { margin: 0 0 6px; text-align: justify; }
        .open {
            margin-top: 10px;
            padding: 8px 10px;
            background: #fffbeb;
            border: 1px solid #fde68a;
            font-size: 8.5pt;
            color: #92400e;
        }
        .signatures { margin-top: 26px; width: 100%; }
        .signatures td { width: 50%; padding-top: 28px; font-size: 8.5pt; color: #4b5563; }
        .line { border-top: 1px solid #9ca3af; padding-top: 4px; }
        .muted { color: #6b7280; font-size: 8pt; }
    </style>
</head>
<body>

@include('partials.company-header')

<h1>Mandato professionale</h1>
<p class="meta">
    <strong>{{ $client['company_name'] }}</strong>
    @if($client['vat_number']) — P.IVA {{ $client['vat_number'] }}@endif<br>
    Mandato {{ $mandate['code'] }} · {{ $mandate['scope_label'] }}
    @if($mandate['program_name']) · {{ $mandate['program_name'] }}@endif<br>
    Validità: dal {{ $mandate['valid_from'] ?: '—' }}@if($mandate['valid_until']) al {{ $mandate['valid_until'] }}@endif
</p>

<h2>Oggetto dell'incarico</h2>
<div class="clause">
    <p>
        Il Cliente conferisce allo Studio l'incarico di assisterlo nelle attività
        di finanza agevolata
        @if($mandate['scope'] === 'framework')
            relative alle misure agevolative di volta in volta individuate e
            accettate dal Cliente
        @else
            relative alla misura «{{ $mandate['program_name'] }}»
        @endif:
        analisi di ammissibilità, predisposizione e presentazione della domanda,
        assistenza nei rapporti con l'ente concedente.
    </p>
</div>

<h2>Condizioni economiche</h2>
<table class="terms">
    <tr>
        <th style="width:62%">Voce</th>
        <th class="amount" style="width:38%">Importo</th>
    </tr>
    <tr>
        <td>
            Istruttoria
            <div class="muted">Dovuta per l'attività di analisi e predisposizione, a prescindere dall'esito.</div>
        </td>
        <td class="amount">{{ $economics['setup_fee_formatted'] }}</td>
    </tr>
    <tr>
        <td>
            Compenso di successo
            <div class="muted">
                {{ $economics['success']['mode_label'] }}@if($mandate['success_fee_minimum_formatted']) · minimo {{ $mandate['success_fee_minimum_formatted'] }}@endif
            </div>
        </td>
        <td class="amount">
            @if($mandate['brackets'])
                @foreach($mandate['brackets'] as $bracket)
                    {{ $bracket }}<br>
                @endforeach
            @else
                da concordare
            @endif
        </td>
    </tr>
    <tr>
        <td>
            Rendicontazione
            <div class="muted">{{ $economics['reporting']['explanation'] }}</div>
        </td>
        <td class="amount">
            @if($economics['reporting']['included'] === true)
                compresa
            @elseif($economics['reporting']['included'] === false)
                {{ $economics['reporting']['amount'] > 0 ? number_format($economics['reporting']['amount'], 2, ',', '.').' €' : 'da concordare' }}
            @else
                da definire
            @endif
        </td>
    </tr>
</table>

{{--
    L'avviso c'è solo quando una condizione è davvero aperta.
    Un documento con un riquadro giallo fisso in fondo smette di essere letto.
--}}
@if($economics['reporting']['included'] === null || ! $mandate['brackets'])
    <div class="open">
        <strong>Condizioni da completare prima della firma.</strong>
        @if(! $mandate['brackets'])
            Il compenso di successo non è stato quotato.
        @endif
        @if($economics['reporting']['included'] === null)
            La rendicontazione non è stata definita: non risulta né compresa né
            quotata a parte.
        @endif
    </div>
@endif

@if($mandate['conditions_note'])
    <h2>Condizioni particolari</h2>
    <div class="clause"><p>{{ $mandate['conditions_note'] }}</p></div>
@endif

<h2>Durata e recesso</h2>
<div class="clause">
    <p>
        Il presente mandato decorre dalla data di sottoscrizione e si intende
        riferito alle attività sopra indicate. Ciascuna parte può recedere con
        comunicazione scritta; restano dovuti i compensi maturati per le attività
        già svolte alla data del recesso.
    </p>
</div>

<table class="signatures">
    <tr>
        <td>
            <div class="line">{{ $studio['name'] }}</div>
            @if($studio['admin_name'])
                <div class="muted">{{ $studio['admin_name'] }}</div>
            @endif
        </td>
        <td>
            <div class="line">{{ $client['company_name'] }}</div>
            <div class="muted">Il legale rappresentante</div>
        </td>
    </tr>
</table>

<p class="muted" style="margin-top:14px;">
    Documento generato il {{ $generatedAt }}@if($generatedBy) da {{ $generatedBy }}@endif.
    @if($mandate['signed_at'])
        Firmato il {{ $mandate['signed_at'] }}@if($mandate['signed_by_name']) da {{ $mandate['signed_by_name'] }}@endif.
    @endif
</p>

@include('partials.software-footer')

</body>
</html>
