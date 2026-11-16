<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Tecnologie e Canali</title>
    <style>
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 12px; color: #111827; margin: 24px; }
        h1, h2, h3 { margin: 0 0 8px 0; }
        .muted { color: #4b5563; font-size: 11px; }
        .section { margin-top: 16px; border: 1px solid #d1d5db; border-radius: 6px; padding: 12px; page-break-inside: avoid; }
        .grid { width: 100%; border-collapse: collapse; margin-top: 8px; }
        .grid td { border: 1px solid #e5e7eb; vertical-align: top; padding: 6px 8px; }
        .label { width: 230px; font-weight: 700; background: #f9fafb; }
        .value { white-space: pre-line; }
        .page-break { page-break-before: always; }
    </style>
</head>
<body>
    @include('partials.company-header')

    <h1>Tecnologie e Canali</h1>
    <p class="muted">
        Progetto: {{ $project->name }} | Cliente: {{ $project->client?->company_name ?? '-' }} | Generato: {{ $generated_at }}
    </p>

    @php
        $isCompactMode = ($export_mode ?? 'full') === 'compact';
        $asIsTools = collect($techCensusEntries)->where('planning_stage', 'as_is')->values();
        $innovationTools = collect($techCensusEntries)->where('planning_stage', 'innovation')->values();
        $communicationTools = collect($techCensusEntries)->where('planning_stage', 'communication')->values();
        $currentChannels = collect($digitalChannels)->where('channel_stage', 'current')->values();
        $toAdoptChannels = collect($digitalChannels)->where('channel_stage', 'to_adopt')->values();
        $fmt = function ($v) {
            $txt = trim((string) ($v ?? ''));
            return $txt === '' ? '-' : preg_replace('/\s+/u', ' ', $txt);
        };
    @endphp

    @if($isCompactMode)
        <div class="section">
            <h3>Executive Summary</h3>
            <table class="grid">
                <tr><td class="label">Strumenti AS-IS</td><td class="value">{{ $asIsTools->count() }}</td></tr>
                <tr><td class="label">Interventi innovazione</td><td class="value">{{ $innovationTools->count() }}</td></tr>
                <tr><td class="label">Strumenti comunicazione</td><td class="value">{{ $communicationTools->count() }}</td></tr>
                <tr><td class="label">Canali attuali</td><td class="value">{{ $currentChannels->count() }}</td></tr>
                <tr><td class="label">Canali da adottare</td><td class="value">{{ $toAdoptChannels->count() }}</td></tr>
            </table>
        </div>

        <div class="section">
            <h3>Top stack attuale (AS-IS)</h3>
            <table class="grid">
                @forelse($asIsTools->take(10) as $item)
                    <tr>
                        <td class="label">{{ $fmt($item->tool_name) }}</td>
                        <td class="value">{{ strtoupper($fmt($item->asset_domain)) }} | {{ $fmt($item->tool_category) }} | In uso: {{ $item->is_actively_used ? 'si' : 'no' }}</td>
                    </tr>
                @empty
                    <tr><td class="value" colspan="2">Nessuna voce AS-IS.</td></tr>
                @endforelse
            </table>
        </div>

        <div class="section">
            <h3>Interventi innovazione prioritari</h3>
            <table class="grid">
                @forelse($innovationTools->take(10) as $item)
                    <tr>
                        <td class="label">{{ $fmt($item->tool_name) }}</td>
                        <td class="value">
                            Criticita: {{ $fmt($item->criticality_reference) }}<br>
                            Proposta: {{ $fmt($item->recommendation) }}
                        </td>
                    </tr>
                @empty
                    <tr><td class="value" colspan="2">Nessun intervento innovazione.</td></tr>
                @endforelse
            </table>
        </div>

        <div class="section">
            <h3>Piano comunicazione</h3>
            <table class="grid">
                <tr><td class="label">Strumenti comunicazione</td><td class="value">{{ $communicationTools->pluck('tool_name')->filter()->take(12)->implode(', ') ?: '-' }}</td></tr>
                <tr><td class="label">Canali attuali</td><td class="value">{{ $currentChannels->pluck('channel_type')->filter()->take(12)->implode(', ') ?: '-' }}</td></tr>
                <tr><td class="label">Canali da adottare</td><td class="value">{{ $toAdoptChannels->pluck('channel_type')->filter()->take(12)->implode(', ') ?: '-' }}</td></tr>
            </table>
        </div>
    @else
    <div class="section">
        <h3>1) Stack attuale strumenti HW/SW (AS-IS)</h3>
        @forelse($asIsTools as $item)
            <table class="grid">
                <tr><td class="label">Nome strumento</td><td class="value">{{ $fmt($item->tool_name) }}</td></tr>
                <tr><td class="label">Categoria</td><td class="value">{{ $fmt($item->tool_category) }}</td></tr>
                <tr><td class="label">Dominio</td><td class="value">{{ $fmt($item->asset_domain) }}</td></tr>
                <tr><td class="label">Tipo servizio</td><td class="value">{{ $fmt($item->service_type) }}</td></tr>
                <tr><td class="label">Software presente</td><td class="value">{{ $fmt($item->existing_software) }}</td></tr>
                <tr><td class="label">Hardware presente</td><td class="value">{{ $fmt($item->existing_hardware) }}</td></tr>
                <tr><td class="label">Presente / Configurato / In uso</td><td class="value">{{ $item->is_present ? 'si' : 'no' }} / {{ $item->is_configured ? 'si' : 'no' }} / {{ $item->is_actively_used ? 'si' : 'no' }}</td></tr>
            </table>
            @if(!$loop->last)<div style="height:8px;"></div>@endif
        @empty
            <p class="muted">Nessuno strumento AS-IS registrato.</p>
        @endforelse
    </div>

    <div class="section">
        <h3>2) Interventi innovazione HW/SW</h3>
        @forelse($innovationTools as $item)
            <table class="grid">
                <tr><td class="label">Intervento / strumento proposto</td><td class="value">{{ $fmt($item->tool_name) }}</td></tr>
                <tr><td class="label">Categoria / Dominio</td><td class="value">{{ $fmt($item->tool_category) }} / {{ $fmt($item->asset_domain) }}</td></tr>
                <tr><td class="label">Criticita di processo</td><td class="value">{{ $fmt($item->criticality_reference) }}</td></tr>
                <tr><td class="label">Gap / criticita</td><td class="value">{{ $fmt($item->gap_notes) }}</td></tr>
                <tr><td class="label">Proposta innovazione</td><td class="value">{{ $fmt($item->recommendation) }}</td></tr>
            </table>
            @if(!$loop->last)<div style="height:8px;"></div>@endif
        @empty
            <p class="muted">Nessun intervento innovazione registrato.</p>
        @endforelse
    </div>

    <div class="section page-break">
        <h3>3) Piano comunicazione - Strumenti</h3>
        @forelse($communicationTools as $item)
            <table class="grid">
                <tr><td class="label">Strumento</td><td class="value">{{ $fmt($item->tool_name) }}</td></tr>
                <tr><td class="label">Categoria</td><td class="value">{{ $fmt($item->tool_category) }}</td></tr>
                <tr><td class="label">Obiettivo</td><td class="value">{{ $fmt($item->recommendation) }}</td></tr>
            </table>
            @if(!$loop->last)<div style="height:8px;"></div>@endif
        @empty
            <p class="muted">Nessuno strumento comunicazione registrato.</p>
        @endforelse
    </div>

    <div class="section">
        <h3>Canali comunicazione attuali</h3>
        @forelse($currentChannels as $item)
            <table class="grid">
                <tr><td class="label">Canale</td><td class="value">{{ $fmt($item->channel_type) }}</td></tr>
                <tr><td class="label">Budget mensile</td><td class="value">{{ $item->monthly_budget ?? '-' }}</td></tr>
                <tr><td class="label">Attivo / Analytics / Strategia</td><td class="value">{{ $item->is_active ? 'si' : 'no' }} / {{ $item->has_analytics ? 'si' : 'no' }} / {{ $item->has_strategy ? 'si' : 'no' }}</td></tr>
                <tr><td class="label">Note performance</td><td class="value">{{ $fmt($item->performance_notes) }}</td></tr>
                <tr><td class="label">Gap note</td><td class="value">{{ $fmt($item->gap_notes) }}</td></tr>
            </table>
            @if(!$loop->last)<div style="height:8px;"></div>@endif
        @empty
            <p class="muted">Nessun canale attuale registrato.</p>
        @endforelse
    </div>

    <div class="section">
        <h3>Canali comunicazione da adottare</h3>
        @forelse($toAdoptChannels as $item)
            <table class="grid">
                <tr><td class="label">Canale</td><td class="value">{{ $fmt($item->channel_type) }}</td></tr>
                <tr><td class="label">Budget mensile</td><td class="value">{{ $item->monthly_budget ?? '-' }}</td></tr>
                <tr><td class="label">Attivo / Analytics / Strategia</td><td class="value">{{ $item->is_active ? 'si' : 'no' }} / {{ $item->has_analytics ? 'si' : 'no' }} / {{ $item->has_strategy ? 'si' : 'no' }}</td></tr>
                <tr><td class="label">Note performance</td><td class="value">{{ $fmt($item->performance_notes) }}</td></tr>
                <tr><td class="label">Gap note</td><td class="value">{{ $fmt($item->gap_notes) }}</td></tr>
            </table>
            @if(!$loop->last)<div style="height:8px;"></div>@endif
        @empty
            <p class="muted">Nessun canale da adottare registrato.</p>
        @endforelse
    </div>
    @endif
@include('partials.software-footer')
</body>
</html>
