<!doctype html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <title>Organigramma aziendale</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #111827; }
        h1 { font-size: 16px; margin: 0 0 8px 0; }
        h2 { font-size: 13px; margin: 14px 0 6px 0; }
        .meta { font-size: 10px; color: #4b5563; margin-bottom: 10px; }
        .svg-wrap { border: 1px solid #d1d5db; padding: 8px; }
        .operators { width: 100%; border-collapse: collapse; margin-top: 8px; }
        .operators th, .operators td { border: 1px solid #d1d5db; padding: 6px; text-align: left; vertical-align: top; }
        .operators th { background: #f3f4f6; }
    </style>
</head>
<body>
    <h1>Organigramma aziendale</h1>
    <div class="meta">
        Progetto: {{ $project->name }}<br>
        Cliente: {{ $project->client?->company_name ?? '-' }}<br>
        File: {{ $orgChart->original_filename }}<br>
        Generato il: {{ $generated_at }}
    </div>

    <h2>Diagramma</h2>
    <div class="svg-wrap">
        {!! $svg !!}
    </div>

    <h2>Operatori</h2>
    <table class="operators">
        <thead>
            <tr>
                <th>Operatore</th>
                <th>Ruolo</th>
                <th>Reparto</th>
                <th>Stato</th>
                <th>Note</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($operators as $operator)
                <tr>
                    <td>{{ $operator['full_name'] ?? '-' }}</td>
                    <td>{{ $operator['role'] ?? '-' }}</td>
                    <td>{{ $operator['department'] ?? '-' }}</td>
                    <td>{{ ($operator['is_active'] ?? false) ? 'attivo' : 'non attivo' }}</td>
                    <td>{{ $operator['notes'] ?? '-' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="5">Nessun operatore disponibile.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
@include('partials.software-footer')
</body>
</html>
