<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Riepilogo Wizard Ascolto</title>
    <style>
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 12px; color: #111827; margin: 24px; }
        h1, h2 { margin: 0 0 8px 0; }
        .muted { color: #4b5563; font-size: 11px; }
        .section { margin-top: 16px; border: 1px solid #d1d5db; border-radius: 6px; padding: 12px; }
        .q { margin-top: 10px; border-top: 1px solid #e5e7eb; padding-top: 8px; }
        .label { font-weight: 700; }
        .value { white-space: pre-line; }
    </style>
</head>
<body>
    @include('partials.company-header')

    <h1>Wizard Ascolto - Riepilogo risposte</h1>
    <p class="muted">
        Progetto: {{ $project->name }} | Cliente: {{ $project->client?->company_name ?? '-' }} | Data: {{ $generated_at }}
    </p>

    @foreach ($areas as $area)
        <div class="section">
            <h2>{{ $area['name'] }}</h2>
            @foreach ($area['questions'] as $question)
                <div class="q">
                    <p class="label">{{ $question['question_text'] }}</p>
                    @if(!empty($question['normative_ref']))
                        <p class="muted">Riferimento: {{ $question['normative_ref'] }}</p>
                    @endif
                    <p class="value"><span class="label">Risposta:</span> {{ $question['response_value'] ?: '-' }}</p>
                    @if(!empty($question['consultant_notes']))
                        <p class="value"><span class="label">Note:</span> {{ $question['consultant_notes'] }}</p>
                    @endif
                </div>
            @endforeach
        </div>
    @endforeach
@include('partials.software-footer')
</body>
</html>

