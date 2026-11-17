{{--
    Riepilogo settimanale «programmato contro fatto».

    Le aziende che richiedono attenzione vengono per prime: se la mail viene
    letta per metà, deve essere la metà che conta.

    Niente importi di contributo né dati di bilancio: azioni, giornate e
    scadenze. I numeri stanno in piattaforma, dove l'accesso è registrato.
--}}
<x-mail::message>
# Buongiorno {{ $recipientName }}

@if($allClear)
Settimana in ordine: nessuna azione in ritardo e nessuna scadenza nei
prossimi {{ $deadlineDays }} giorni sui clienti che segui.
@else
Ecco come stanno i clienti che segui rispetto a quanto era programmato.
@endif

**In totale:** {{ $totals['clients'] ?? 0 }} aziende,
{{ $totals['projects'] ?? 0 }} commesse,
{{ $totals['applications'] ?? 0 }} pratiche aperte.
@if(($totals['late_actions'] ?? 0) > 0)
{{ $totals['late_actions'] }} azioni in ritardo.
@endif
@if(($totals['deadlines_soon'] ?? 0) > 0)
{{ $totals['deadlines_soon'] }} scadenze entro {{ $deadlineDays }} giorni.
@endif

@if(($totals['planned_days'] ?? 0) > 0)
Giornate: **{{ $totals['consumed_days'] }} consuntivate** su
{{ $totals['planned_days'] }} previste
({{ $totals['days_variance'] > 0 ? '+' : '' }}{{ $totals['days_variance'] }} gg,
{{ $hoursPerDay }} ore per giornata).
@endif

@foreach($clients as $client)
## {{ $client['company_name'] }}@if($client['needs_attention']) — da guardare @endif

@foreach($client['projects'] as $project)
- **{{ $project['name'] }}** ({{ $project['current_phase'] }}):
{{ $project['completed'] }} azioni completate su {{ $project['planned'] }}{{ $project['completion_percent'] === null ? '' : ', '.$project['completion_percent'].'%' }}.
@if($project['late'] > 0)
  **{{ $project['late'] }} in ritardo**{{ count($project['late_titles']) === 0 ? '' : ': '.implode('; ', $project['late_titles']) }}.
@endif
@if($project['planned_days'] > 0)
  Giornate: {{ $project['consumed_days'] }} su {{ $project['planned_days'] }} previste ({{ $project['days_variance'] > 0 ? '+' : '' }}{{ $project['days_variance'] }}).
@endif
@endforeach

@foreach($client['applications'] as $application)
- **{{ $application['program_name'] ?? $application['code'] }}** — {{ $application['status_label'] }}{{ $application['spent_percent'] === null ? '' : ', spesa al '.$application['spent_percent'].'% del piano' }}.
@foreach($application['deadlines'] as $deadline)
  {{-- Un ternario e non @if/@else inline: Blade NON compila un @endif
       preceduto da una lettera (lo scarta per non rompere gli indirizzi
       email), e la direttiva finiva nella mail come testo. --}}
  {{ $deadline['kind'] }}: {{ \Illuminate\Support\Carbon::parse($deadline['date'])->format('d/m/Y') }} — {{ $deadline['is_overdue'] ? '**già passata**' : 'fra '.$deadline['days'].' giorni' }}.
@endforeach
@if($application['unmet_rules'] > 0)
  {{ $application['unmet_rules'] }} regole del bando non ancora rispettate.
@endif
@endforeach

@endforeach

<x-mail::button :url="route('grants.dashboard')">
Apri il cruscotto
</x-mail::button>

I dettagli, l'elenco completo dei ritardi e le domande libere stanno in
piattaforma: da «Assistente» puoi chiedere per esempio «cosa è in ritardo?»
oppure «quali pratiche hanno la rendicontazione entro 60 giorni e la spesa
sotto il 70%?».

Questo riepilogo arriva il lunedì. Puoi disattivarlo dal tuo profilo.

@include('partials.software-footer')
</x-mail::message>
