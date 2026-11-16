<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Validazione processi — {{ $operator->full_name }}</title>
    <style>
        body {
            font-family: DejaVu Sans, Arial, sans-serif;
            font-size: 11px;
            color: #111827;
            margin: 24px;
        }
        h1, h2, h3, h4 {
            margin: 0 0 8px 0;
        }
        .muted {
            color: #4b5563;
            font-size: 10px;
        }
        .section {
            margin-top: 14px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            padding: 12px;
            page-break-inside: avoid;
        }
        .grid {
            width: 100%;
            border-collapse: collapse;
            margin-top: 8px;
        }
        .grid td, .grid th {
            border: 1px solid #e5e7eb;
            vertical-align: top;
            padding: 5px 7px;
        }
        .label {
            width: 200px;
            font-weight: 700;
            background: #f9fafb;
        }
        .value {
            white-space: pre-line;
        }
        .summary-grid th {
            background: #f3f4f6;
            font-weight: 700;
            text-align: left;
        }
        .pdf-header {
            border-bottom: 1px solid #d1d5db;
            padding-bottom: 10px;
            margin-bottom: 12px;
        }
        .pdf-header-table {
            width: 100%;
            border-collapse: collapse;
        }
        .pdf-header-table td {
            vertical-align: top;
        }
        .pdf-header-left { width: 78%; }
        .pdf-header-right { width: 22%; text-align: right; }
        .pdf-header-logo img {
            height: 48px;
            max-width: 160px;
            object-fit: contain;
        }
        .pdf-header-line-strong {
            margin: 0;
            font-size: 14px;
            font-weight: 700;
        }
        .pdf-header-line {
            margin: 2px 0 0 0;
            font-size: 10px;
            color: #4b5563;
        }
        .badge {
            display: inline-block;
            border: 1px solid #d1d5db;
            border-radius: 999px;
            padding: 2px 8px;
            font-size: 9px;
            margin-right: 4px;
        }
        .badge-process { background: #eff6ff; color: #1d4ed8; }
        .badge-procedure { background: #ecfdf5; color: #047857; }
        .badge-in { background: #fff7ed; color: #c2410c; }
        .badge-out { background: #faf5ff; color: #7e22ce; }
        .process-page { page-break-before: always; }
        .check-row td { height: 28px; }
        .intro-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            padding: 10px;
            margin-top: 10px;
        }
    </style>
</head>
<body>
    @php
        $formatCell = function ($value, ?int $maxChars = null): string {
            $text = trim((string) ($value ?? ''));
            if ($text === '') {
                return '-';
            }
            $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
            if (is_int($maxChars) && $maxChars > 0 && mb_strlen($text) > $maxChars) {
                return rtrim(mb_substr($text, 0, $maxChars - 1)).'…';
            }
            return $text;
        };

        $renderProcessTable = function ($process) use ($formatCell, $project): void {
            ?>
            <table class="grid">
                <tr><td class="label">Tipo</td><td class="value">{{ ($process->kind ?? 'process') === 'procedure' ? 'Procedura' : 'Processo' }}</td></tr>
                <tr><td class="label">Codice</td><td class="value">{{ $process->code ?: '-' }}</td></tr>
                <tr><td class="label">Nome</td><td class="value">{{ $process->name }}</td></tr>
                @if(($process->kind ?? 'process') === 'procedure')
                    <tr><td class="label">Processo padre</td><td class="value">{{ ($process->parentProcess?->code ?: '-') . ' — ' . ($process->parentProcess?->name ?: '-') }}</td></tr>
                @endif
                <tr><td class="label">Reparto</td><td class="value">{{ $process->clientOperator?->department ?: $process->functional_area ?: $process->area ?: '-' }}</td></tr>
                <tr><td class="label">Figura</td><td class="value">{{ $process->owner_role ?: '-' }}</td></tr>
                <tr><td class="label">Trigger / attivazione</td><td class="value">{{ $formatCell($process->trigger_event) }}</td></tr>
                <tr><td class="label">Chi è coinvolto negli step</td><td class="value">{{ $formatCell($process->participants_by_step) }}</td></tr>
                <tr><td class="label">Input</td><td class="value">{{ $formatCell($process->input_description) }}</td></tr>
                <tr><td class="label">Output</td><td class="value">{{ $formatCell($process->output_description) }}</td></tr>
                <tr><td class="label">Strumenti</td><td class="value">{{ $formatCell($process->tools_used) }}</td></tr>
                <tr><td class="label">Documenti / moduli</td><td class="value">{{ $formatCell($process->documents_modules) }}</td></tr>
                <tr><td class="label">Criticità</td><td class="value">{{ $formatCell($process->criticalities) }}</td></tr>
                <tr><td class="label">Miglioramenti</td><td class="value">{{ $formatCell($process->improvement_opportunities) }}</td></tr>
                <tr><td class="label">Descrizione</td><td class="value">{{ $formatCell($process->description) }}</td></tr>
                <tr><td class="label">Procedura scritta</td><td class="value">{{ $process->has_written_procedure ?: '-' }}</td></tr>
                <tr><td class="label">Osservazioni consulente</td><td class="value">{{ $formatCell($process->consultant_observations) }}</td></tr>
            </table>
            <?php
        };
    @endphp

    @if(!empty($for_pdf))
        @php
            $companyName = config('owner_company.display_name', '');
            $logoDataUri = null;
            $logoPath = public_path('storage/pan4a/branding/logos/logo_pan_small.png');
            if (is_string($logoPath) && file_exists($logoPath)) {
                $logoBinary = @file_get_contents($logoPath);
                if (is_string($logoBinary) && $logoBinary !== '') {
                    $logoDataUri = 'data:image/png;base64,'.base64_encode($logoBinary);
                }
            }
        @endphp
        <div class="pdf-header">
            <table class="pdf-header-table">
                <tr>
                    <td class="pdf-header-left">
                        <p class="pdf-header-line-strong">{{ $companyName }}</p>
                        <p class="pdf-header-line">Scheda validazione processi e procedure per risorsa</p>
                    </td>
                    <td class="pdf-header-right">
                        @if($logoDataUri)
                            <div class="pdf-header-logo"><img src="{{ $logoDataUri }}" alt="{{ $companyName }}"></div>
                        @endif
                    </td>
                </tr>
            </table>
        </div>
    @else
        @include('partials.company-header')
    @endif

    <h1>Validazione processi e procedure</h1>
    <p class="muted">
        Progetto: {{ $project->name }} |
        Cliente: {{ $project->client?->company_name ?? '-' }} |
        Generato: {{ $generated_at }}
    </p>

    <div class="intro-box">
        <h2 style="font-size:13px;">Risorsa in validazione</h2>
        <table class="grid" style="margin-top:6px;">
            <tr><td class="label">Nome e cognome</td><td class="value">{{ $operator->full_name }}</td></tr>
            <tr><td class="label">Figura / ruolo</td><td class="value">{{ $operator->role ?: '-' }}</td></tr>
            <tr><td class="label">Reparto / funzione</td><td class="value">{{ $operator->department ?: '-' }}</td></tr>
        </table>
        <p class="muted" style="margin-top:8px;">
            Questo documento riepiloga processi e procedure di competenza della risorsa e le integrazioni con altri reparti/risorse,
            per supportare la validazione formale e il controllo incrociato (es. procedure di Gaia che interagiscono con Fabio).
        </p>
    </div>

    <div class="section">
        <h3>Riepilogo numerico</h3>
        <table class="grid summary-grid">
            <tr>
                <th>Processi di competenza</th>
                <th>Procedure di competenza</th>
                <th>Integrazioni in uscita</th>
                <th>Integrazioni in entrata</th>
                <th>Risorse collegate</th>
            </tr>
            <tr>
                <td>{{ $owned_processes->count() }}</td>
                <td>{{ $owned_procedures->count() }}</td>
                <td>{{ count($outgoing_integrations) }}</td>
                <td>{{ count($incoming_integrations) }}</td>
                <td>{{ count($related_operators) }}</td>
            </tr>
        </table>
    </div>

    @if(count($related_operators) > 0)
        <div class="section">
            <h3>Risorse collegate (integrazione cross-reparto)</h3>
            <table class="grid summary-grid">
                <thead>
                    <tr>
                        <th>Nome</th>
                        <th>Ruolo</th>
                        <th>Reparto</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($related_operators as $related)
                        <tr>
                            <td>{{ $related['full_name'] }}</td>
                            <td>{{ $related['role'] ?: '-' }}</td>
                            <td>{{ $related['department'] ?: '-' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="section">
        <h3>Integrazioni in uscita — processi/procedure che coinvolgono altre risorse</h3>
        @forelse($outgoing_integrations as $integration)
            <div style="margin-top:8px; padding-top:8px; border-top:1px solid #e5e7eb;">
                <p style="margin:0 0 4px 0;">
                    <span class="badge badge-out">Uscita</span>
                    <span class="badge {{ ($integration['process_kind'] ?? '') === 'procedure' ? 'badge-procedure' : 'badge-process' }}">
                        {{ ($integration['process_kind'] ?? '') === 'procedure' ? 'Procedura' : 'Processo' }}
                    </span>
                    <strong>{{ $integration['process_code'] ?: '-' }}</strong> — {{ $integration['process_name'] }}
                </p>
                <p class="muted" style="margin:0 0 4px 0;">
                    Reparto origine: {{ $integration['owner_department'] ?? '-' }} |
                    Risorsa coinvolta: <strong>{{ $integration['counterpart_name'] }}</strong>
                    ({{ $integration['counterpart_department'] ?: 'reparto non indicato' }})
                </p>
                <p class="value" style="margin:0;">{{ $integration['participants_excerpt'] }}</p>
            </div>
        @empty
            <p class="muted">Nessuna integrazione in uscita rilevata nei campi «Chi è coinvolto negli step».</p>
        @endforelse
    </div>

    <div class="section">
        <h3>Integrazioni in entrata — processi/procedure di altri reparti che coinvolgono questa risorsa</h3>
        @forelse($incoming_integrations as $integration)
            <div style="margin-top:8px; padding-top:8px; border-top:1px solid #e5e7eb;">
                <p style="margin:0 0 4px 0;">
                    <span class="badge badge-in">Entrata</span>
                    <span class="badge {{ ($integration['process_kind'] ?? '') === 'procedure' ? 'badge-procedure' : 'badge-process' }}">
                        {{ ($integration['process_kind'] ?? '') === 'procedure' ? 'Procedura' : 'Processo' }}
                    </span>
                    <strong>{{ $integration['process_code'] ?: '-' }}</strong> — {{ $integration['process_name'] }}
                </p>
                <p class="muted" style="margin:0 0 4px 0;">
                    Risorsa titolare: <strong>{{ $integration['source_name'] }}</strong>
                    ({{ $integration['source_department'] ?: 'reparto non indicato' }}) |
                    Ruolo: {{ $integration['source_role'] ?: '-' }}
                </p>
                <p class="value" style="margin:0;">{{ $integration['participants_excerpt'] }}</p>
            </div>
        @empty
            <p class="muted">Nessuna integrazione in entrata rilevata.</p>
        @endforelse
    </div>

    <h2 style="margin-top:18px; page-break-before: always;">Processi di competenza</h2>
    @forelse($owned_processes as $index => $process)
        <div class="{{ !empty($for_pdf) && $index > 0 ? 'process-page' : '' }}">
            <div class="section">
                <h3>{{ $index + 1 }}. {{ $process->code ?: 'Senza codice' }} — {{ $process->name }}</h3>
                @php $renderProcessTable($process); @endphp
            </div>
        </div>
    @empty
        <div class="section"><p class="muted">Nessun processo macro mappato direttamente su questa risorsa.</p></div>
    @endforelse

    <h2 style="margin-top:18px; page-break-before: always;">Procedure di competenza (per reparto)</h2>
    @php
        $proceduresByDepartment = $owned_procedures->groupBy(function ($process) {
            return trim((string) ($process->clientOperator?->department ?: $process->functional_area ?: $process->area ?: 'Reparto non indicato'));
        });
    @endphp
    @forelse($proceduresByDepartment as $department => $procedures)
        <h3 style="margin-top:14px;">Reparto: {{ $department }}</h3>
        @foreach($procedures as $index => $process)
            <div class="{{ !empty($for_pdf) ? 'process-page' : '' }}">
                <div class="section">
                    <h4>{{ $process->code ?: 'Senza codice' }} — {{ $process->name }}</h4>
                    @php $renderProcessTable($process); @endphp
                </div>
            </div>
        @endforeach
    @empty
        <div class="section"><p class="muted">Nessuna procedura mappata su questa risorsa.</p></div>
    @endforelse

    <div class="section" style="page-break-before: always;">
        <h3>Checklist validazione (compilazione manuale)</h3>
        <table class="grid summary-grid">
            <thead>
                <tr>
                    <th style="width:28px;">OK</th>
                    <th>Codice</th>
                    <th>Scheda</th>
                    <th>Integrazioni verificate</th>
                    <th>Note validatore</th>
                </tr>
            </thead>
            <tbody>
                @foreach($owned_processes->merge($owned_procedures) as $process)
                    <tr class="check-row">
                        <td></td>
                        <td>{{ $process->code ?: '-' }}</td>
                        <td>{{ $process->name }}</td>
                        <td></td>
                        <td></td>
                    </tr>
                @endforeach
                @if($owned_processes->isEmpty() && $owned_procedures->isEmpty())
                    <tr><td colspan="5" class="muted">Nessuna scheda da validare.</td></tr>
                @endif
            </tbody>
        </table>
        <p class="muted" style="margin-top:12px;">
            Firma validatore: _____________________________ Data: _______________
        </p>
    </div>
@include('partials.software-footer')
</body>
</html>
