@include('partials.company-header')

<p>Gentile cliente,</p>

<p>{{ $payload['intro'] }}</p>

<p>
    <strong>Progetto:</strong> {{ $payload['project_name'] }}<br>
    <strong>Cliente:</strong> {{ $payload['client_name'] }}<br>
    <strong>Fase corrente:</strong> {{ $payload['current_phase'] }}<br>
    <strong>Stato:</strong> {{ $payload['status'] }}
</p>

<p>
    <strong>Ore consuntivate:</strong> {{ $payload['kpi']['total_hours'] }}<br>
    <strong>Azioni completate:</strong> {{ $payload['kpi']['actions_completed'] }} / {{ $payload['kpi']['actions_total'] }}<br>
    <strong>Avanzamento stimato:</strong> {{ $payload['kpi']['progress_percentage'] }}%
</p>

@if(!empty($payload['details']))
    <p><strong>Dettaglio operativo</strong></p>
    <ul>
        @foreach($payload['details'] as $detail)
            <li>{{ $detail }}</li>
        @endforeach
    </ul>
@endif

@if(!empty($payload['custom_message']))
    <p><strong>Messaggio del consulente</strong></p>
    <p>{!! nl2br(e($payload['custom_message'])) !!}</p>
@endif

<p>
    Questo aggiornamento e' stato generato dalla piattaforma {{ config('fianca.product.name', 'FIANCA Growth') }}.
    @if(config('owner_company.pec'))
        Contatti: {{ config('owner_company.pec') }}
    @elseif(config('owner_company.email'))
        Contatti: {{ config('owner_company.email') }}
    @endif
</p>
