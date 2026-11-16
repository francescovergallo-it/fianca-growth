<!DOCTYPE html>
<html lang="it">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Priorità di Intervento — {{ $report->client_name }}</title>
<style>
  @page { margin: 42px 36px 50px 36px; }
  * { box-sizing: border-box; }
  body {
    font-family: DejaVu Sans, Arial, Helvetica, sans-serif;
    font-size: 9.5pt;
    color: #1a1a1a;
    line-height: 1.35;
  }
  .doc-header {
    border-bottom: 2px solid #1F3864;
    padding-bottom: 10px;
    margin-bottom: 14px;
  }
  table.doc-header-table { width: 100%; border-collapse: collapse; }
  table.doc-header-table td { vertical-align: middle; padding: 0; }
  .doc-header-logo { width: 72px; }
  .doc-header-logo img { max-height: 52px; max-width: 72px; height: auto; }
  .doc-produced-label { font-size: 7.5pt; color: #555; text-transform: uppercase; letter-spacing: 0.3px; }
  .doc-produced-name { font-size: 11pt; font-weight: bold; color: #1F3864; margin-top: 2px; }
  .doc-links { font-size: 8pt; color: #1F3864; margin-top: 4px; line-height: 1.45; }
  .doc-links a { color: #1F3864; text-decoration: none; }
  .doc-admin { font-size: 8pt; color: #444; margin-top: 5px; }
  .company-line { font-size: 7.5pt; color: #666; margin-top: 8px; padding-top: 6px; border-top: 1px solid #e5e5e5; }
  .cover-title {
    font-size: 20pt;
    font-weight: bold;
    color: #fff;
    background: #1F3864;
    padding: 14px 18px;
    margin: 0 0 10px;
  }
  .cover-subtitle { font-size: 14pt; font-weight: bold; color: #1F3864; margin-bottom: 6px; }
  .cover-meta { font-size: 8.5pt; color: #555; margin-bottom: 14px; line-height: 1.5; }
  table.kpi-table { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin-bottom: 16px; }
  table.kpi-table td {
    width: 25%;
    text-align: center;
    vertical-align: middle;
    padding: 12px 6px;
    color: #fff;
  }
  .kpi-1 { background: #C00000; }
  .kpi-2 { background: #C55A11; }
  .kpi-3 { background: #7B5E00; }
  .kpi-4 { background: #375623; }
  .kpi-number { font-size: 26pt; font-weight: bold; line-height: 1; }
  .kpi-label { font-size: 7.5pt; font-weight: bold; margin-top: 4px; }
  .kpi-sub { font-size: 7pt; margin-top: 2px; opacity: 0.9; }
  .consultant-note {
    background: #EEF5FB;
    border-left: 4px solid #2E75B6;
    padding: 10px 12px;
    margin-bottom: 16px;
    font-size: 8.5pt;
  }
  .consultant-note-title { font-weight: bold; color: #1F3864; margin-bottom: 4px; }
  .section-header {
    padding: 9px 12px;
    margin: 14px 0 8px;
    font-size: 11.5pt;
    font-weight: bold;
    color: #fff;
    line-height: 1.3;
  }
  .section-sub { font-size: 8pt; font-weight: normal; display: block; margin-top: 3px; }
  .section-1 { background: #C00000; }
  .section-2 { background: #C55A11; }
  .section-3 { background: #7B5E00; }
  .section-4 { background: #375623; }
  table.item-table {
    width: 100%;
    border-collapse: collapse;
    margin-bottom: 8px;
    page-break-inside: avoid;
  }
  table.item-table td { vertical-align: top; border: 1px solid #d0d0d0; }
  .item-left {
    width: 17%;
    background: #f7f7f7;
    text-align: center;
    padding: 10px 6px;
  }
  .item-right { padding: 10px 12px; }
  .item-number { font-size: 17pt; font-weight: bold; line-height: 1; }
  .item-code { font-size: 8pt; font-weight: bold; color: #1F3864; margin-top: 6px; }
  .item-operator { font-size: 7.5pt; color: #666; margin-top: 4px; }
  .item-area { font-size: 7pt; color: #888; margin-top: 2px; }
  .item-title { font-size: 10pt; font-weight: bold; color: #1F3864; margin-bottom: 5px; line-height: 1.25; }
  .item-rationale { font-size: 8pt; color: #444; font-style: italic; margin-bottom: 6px; line-height: 1.35; }
  .item-deadline { font-size: 7.5pt; color: #666; margin-bottom: 6px; }
  ul.item-bullets { margin: 0; padding: 0 0 0 14px; list-style-type: disc; }
  ul.item-bullets li { font-size: 8.5pt; color: #333; margin-bottom: 3px; line-height: 1.35; }
  .border-left-1 { border-left: 4px solid #C00000; }
  .border-left-2 { border-left: 4px solid #C55A11; }
  .border-left-3 { border-left: 4px solid #7B5E00; }
  .border-left-4 { border-left: 4px solid #375623; }
  table.summary-table { width: 100%; border-collapse: collapse; font-size: 8pt; margin-top: 8px; }
  table.summary-table th {
    background: #1F3864;
    color: #fff;
    padding: 6px 8px;
    text-align: left;
    font-weight: bold;
  }
  table.summary-table td { padding: 5px 8px; border-bottom: 1px solid #e0e0e0; vertical-align: top; }
  table.summary-table tr:nth-child(even) td { background: #f8f8f8; }
  .page-footer {
    position: fixed;
    bottom: -28px;
    left: 0;
    right: 0;
    font-size: 7pt;
    color: #888;
    text-align: center;
    border-top: 1px solid #ddd;
    padding-top: 6px;
  }
  .page-break { page-break-before: always; }
</style>
</head>
<body>

@php
    use App\Support\InterventionPdfFormatter as PdfFmt;
    $sectionLabels = [
        1 => ['PRIORITÀ 1 — INTERVENTO IMMEDIATO', 'section-1', 'Entro 15 giorni · Rischio legale e operativo in corso'],
        2 => ['PRIORITÀ 2 — BREVE TERMINE', 'section-2', 'Entro 30 giorni · Efficienza operativa e riduzione errori'],
        3 => ['PRIORITÀ 3 — MEDIO TERMINE', 'section-3', 'Entro 90 giorni · Consolidamento e digitalizzazione'],
        4 => ['PRIORITÀ 4 — STRUTTURALE', 'section-4', 'Entro 6 mesi · Trasformazione e controllo di gestione'],
    ];
    $panLogoSrc = PdfFmt::panLogoDataUri();

    // Dati dello studio che eroga il servizio: prima erano scritti nel
    // codice di questa vista, quindi il documento era inutilizzabile da un
    // altro studio.
    $studioName = trim((string) config('owner_company.display_name', ''));
    $studioSubtitle = trim((string) config('owner_company.subtitle', ''));
    $studioAdmin = trim((string) config('owner_company.admin_name', ''));
    $studioAddress = trim((string) config('owner_company.address', ''));
    $studioCity = trim((string) config('owner_company.city', ''));
    $studioProvince = trim((string) config('owner_company.province', ''));
    $studioVat = trim((string) config('owner_company.vat_number', ''));

    $studioLinks = array_values(array_filter(array_map(
        fn (?string $url): string => $url === null ? '' : (preg_replace('#^https?://(www\.)?|/$#', '', $url) ?? $url),
        [
            config('owner_company.website_url'),
            config('owner_company.personal_website_url'),
        ]
    )));

    $studioPlace = trim(implode(', ', array_filter([
        $studioAddress,
        trim($studioCity.($studioProvince !== '' ? ' ('.$studioProvince.')' : '')),
    ])));
@endphp

<div class="doc-header">
  <table class="doc-header-table" cellspacing="0" cellpadding="0">
    <tr>
      @if($panLogoSrc)
        <td class="doc-header-logo" style="width: 88px; padding-right: 14px;">
          <img src="{{ $panLogoSrc }}" alt="" style="max-height: 56px; max-width: 88px; width: auto; height: auto;">
        </td>
      @endif
      <td>
        <div class="doc-produced-label">Documento prodotto da</div>
        <div class="doc-produced-name">
          {{ $studioName }}@if($studioSubtitle !== '') — {{ $studioSubtitle }}@endif
        </div>
        @if($studioLinks !== [])
          <div class="doc-links">{!! implode(' &nbsp;·&nbsp; ', $studioLinks) !!}</div>
        @endif
        @if($studioAdmin !== '')
          <div class="doc-admin">L'amministratore: <strong>{{ $studioAdmin }}</strong></div>
        @endif
        @if($studioPlace !== '' || $studioVat !== '')
          <div class="company-line">
            {{ $studioPlace }}@if($studioPlace !== '' && $studioVat !== '') · @endif@if($studioVat !== '')P.IVA {{ $studioVat }}@endif
          </div>
        @endif
      </td>
    </tr>
  </table>
</div>

<div class="cover-title">PRIORITÀ DI INTERVENTO</div>
<div class="cover-subtitle">{{ $report->client_name }}</div>
<div class="cover-meta">
  {{ PdfFmt::areaFilterLabel($report->filter_areas) }}<br>
  Periodo: {{ $report->report_period ?: now()->translatedFormat('F Y') }}
  · {{ $report->intervention_count }} interventi
  · Generato il {{ now()->format('d/m/Y') }}
</div>

<table class="kpi-table" cellspacing="0" cellpadding="0">
  <tr>
    @foreach([1 => 'IMMEDIATO', 2 => 'BREVE TERMINE', 3 => 'MEDIO TERMINE', 4 => 'STRUTTURALE'] as $lvl => $label)
      <td class="kpi-{{ $lvl }}">
        <div class="kpi-number">{{ $counts[$lvl] ?? 0 }}</div>
        <div class="kpi-label">{{ $label }}</div>
        <div class="kpi-sub">{{ ['Entro 15 gg', 'Entro 30 gg', 'Entro 90 gg', 'Entro 6 mesi'][$lvl - 1] }}</div>
      </td>
    @endforeach
  </tr>
</table>

@if($report->consultant_note)
  <div class="consultant-note">
    <div class="consultant-note-title">NOTA DEL CONSULENTE</div>
    {!! nl2br(e($report->consultant_note)) !!}
  </div>
@endif

@foreach([1, 2, 3, 4] as $level)
  @php $items = $interventions->where('priority_level', $level); @endphp
  @if($items->count() > 0)
    <div class="{{ $level > 1 ? 'page-break' : '' }}">
      <div class="section-header {{ $sectionLabels[$level][1] }}">
        {{ $sectionLabels[$level][0] }}
        <span class="section-sub">{{ $sectionLabels[$level][2] }} · {{ $items->count() }} interventi</span>
      </div>

      @foreach($items->sortBy('sequence_number') as $item)
        @php
          $color = PdfFmt::LEVEL_COLORS[$level] ?? '#333';
          $rationale = PdfFmt::displayRationale($item->rationale);
          $bullets = PdfFmt::displayBullets($item->body, $item->process_codes);
          if ($bullets === [] && $rationale !== '') {
              $bullets = [$rationale];
              $rationale = '';
          }
        @endphp
        <table class="item-table" cellspacing="0" cellpadding="0">
          <tr>
            <td class="item-left">
              <div class="item-number" style="color: {{ $color }}">{{ str_pad((string) $item->sequence_number, 2, '0', STR_PAD_LEFT) }}</div>
              <div class="item-code">{{ $item->process_codes }}</div>
              @if($item->operator_name)
                <div class="item-operator">{{ $item->operator_name }}</div>
              @endif
              <div class="item-area">{{ $item->area_code }}</div>
            </td>
            <td class="item-right border-left-{{ $level }}">
              <div class="item-title">{{ $item->title }}</div>
              @if($rationale !== '' && $rationale !== $item->title)
                <div class="item-rationale">{{ $rationale }}</div>
              @endif
              @if($item->deadline_date)
                <div class="item-deadline">Scadenza indicativa: {{ $item->deadline_date->format('d/m/Y') }}</div>
              @endif
              @if($bullets !== [])
                <ul class="item-bullets">
                  @foreach($bullets as $bullet)
                    <li>{{ $bullet }}</li>
                  @endforeach
                </ul>
              @endif
            </td>
          </tr>
        </table>
      @endforeach
    </div>
  @endif
@endforeach

<div class="page-break">
  <div class="section-header" style="background: #1F3864;">
    RIEPILOGO COMPLETO
    <span class="section-sub">{{ $report->intervention_count }} interventi · ordinati per priorità e sequenza</span>
  </div>
  <table class="summary-table">
    <thead>
      <tr>
        <th width="5%">#</th>
        <th width="14%">Codice</th>
        <th width="36%">Intervento</th>
        <th width="22%">Reparto</th>
        <th width="13%">Operatore</th>
        <th width="10%">Priorità</th>
      </tr>
    </thead>
    <tbody>
      @foreach($interventions->sortBy('sequence_number') as $item)
        <tr>
          <td style="font-weight:bold; color:{{ PdfFmt::LEVEL_COLORS[$item->priority_level] ?? '#333' }}">
            {{ str_pad((string) $item->sequence_number, 2, '0', STR_PAD_LEFT) }}
          </td>
          <td style="font-weight:bold; color:#1F3864;">{{ $item->process_codes }}</td>
          <td>{{ $item->title }}</td>
          <td>{{ $item->functional_area }}</td>
          <td>{{ $item->operator_name }}</td>
          <td>{{ PdfFmt::LEVEL_LABELS[$item->priority_level] ?? '-' }}</td>
        </tr>
      @endforeach
    </tbody>
  </table>
</div>

<div class="page-footer">
  {{ $studioName }} per {{ $report->client_name }} · Documento riservato — uso interno · {{ now()->format('d/m/Y H:i') }}
</div>

@include('partials.software-footer')

</body>
</html>
