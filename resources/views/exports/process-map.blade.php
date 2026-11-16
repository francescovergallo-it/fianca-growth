<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Mappatura processi</title>
    <style>
        body {
            font-family: DejaVu Sans, Arial, sans-serif;
            font-size: 12px;
            color: #111827;
            margin: 24px;
        }
        h1, h2, h3 {
            margin: 0 0 8px 0;
        }
        .muted {
            color: #4b5563;
            font-size: 11px;
        }
        .section {
            margin-top: 16px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            padding: 12px;
        }
        .grid {
            width: 100%;
            border-collapse: collapse;
            margin-top: 8px;
        }
        .grid td {
            border: 1px solid #e5e7eb;
            vertical-align: top;
            padding: 6px 8px;
        }
        .people-grid {
            width: 100%;
            border-collapse: collapse;
            margin-top: 10px;
            margin-bottom: 14px;
            font-size: 11px;
        }
        .people-grid th,
        .people-grid td {
            border: 1px solid #e5e7eb;
            padding: 6px 8px;
            text-align: left;
            vertical-align: top;
        }
        .people-grid th {
            background: #f9fafb;
            font-weight: 700;
        }
        .label {
            width: 220px;
            font-weight: 700;
            background: #f9fafb;
        }
        .value {
            white-space: pre-line;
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
        .pdf-header-left {
            width: 78%;
        }
        .pdf-header-right {
            width: 22%;
            text-align: right;
        }
        .pdf-header-logo {
            margin: 0;
        }
        .pdf-header-logo img {
            height: 52px;
            max-width: 180px;
            object-fit: contain;
        }
        .pdf-header-line {
            margin: 0;
            font-size: 11px;
            color: #4b5563;
        }
        .pdf-header-line-strong {
            margin: 0;
            font-size: 15px;
            font-weight: 700;
            color: #111827;
        }
        .pdf-header-line-focus {
            margin: 4px 0 0 0;
            font-size: 11px;
            color: #1f2937;
            font-weight: 600;
        }
        .page-break {
            page-break-before: always;
        }
        .section {
            page-break-inside: avoid;
        }
        .process-page {
            page-break-before: always;
        }
    </style>
</head>
<body>
    @if(!empty($for_pdf))
        @php
            $companyName = config('owner_company.display_name', '');
            $companyAddress = trim((string) config('owner_company.address', ''));
            $companyCity = trim((string) config('owner_company.city', ''));
            $companyProvince = trim((string) config('owner_company.province', ''));
            $companyVat = trim((string) config('owner_company.vat_number', ''));
            $companyRea = trim((string) config('owner_company.rea_number', ''));
            $companyPec = trim((string) config('owner_company.pec', ''));
            $companyEmail = trim((string) config('owner_company.email', ''));
            $companySdi = trim((string) config('owner_company.sdi_code', ''));
            $logoDataUri = null;
            $logoPath = public_path('storage/pan4a/branding/logos/logo_pan_small.png');
            if (is_string($logoPath) && $logoPath !== '' && file_exists($logoPath)) {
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
                        <p class="pdf-header-line-focus">Direzione Aziendale | Marketing | Comunicazione | Sviluppo Etico e Umano</p>
                        @if($companyAddress !== '' || $companyCity !== '' || $companyProvince !== '')
                            <p class="pdf-header-line" style="margin-top:4px;">
                                {{ trim($companyAddress.' '.$companyCity.' ('.$companyProvince.')') }}
                            </p>
                        @endif
                        <p class="pdf-header-line" style="margin-top:2px;">
                            @if($companyVat !== '') P.IVA {{ $companyVat }} @endif
                            @if($companyRea !== '') | REA {{ $companyRea }} @endif
                            @if($companySdi !== '') | SDI {{ $companySdi }} @endif
                        </p>
                        @if($companyPec !== '' || $companyEmail !== '')
                            <p class="pdf-header-line" style="margin-top:2px;">
                                @if($companyPec !== '') PEC {{ $companyPec }} @endif
                                @if($companyEmail !== '') | Email {{ $companyEmail }} @endif
                            </p>
                        @endif
                    </td>
                    <td class="pdf-header-right">
                        @if($logoDataUri)
                            <div class="pdf-header-logo">
                                <img src="{{ $logoDataUri }}" alt="{{ $companyName }}">
                            </div>
                        @endif
                    </td>
                </tr>
            </table>
        </div>
    @else
        @include('partials.company-header')
    @endif

    <h1>Mappatura processi e procedure</h1>
    <p class="muted">
        Progetto: {{ $project->name }} | Cliente: {{ $project->client?->company_name ?? '-' }} | Generato: {{ $generated_at }}
    </p>
    @php
        $filters = collect($applied_filters ?? [])
            ->filter(fn ($value) => is_string($value) && trim($value) !== '')
            ->map(fn ($value, $key) => match ($key) {
                'area' => 'Area: '.$value,
                'department' => 'Reparto: '.$value,
                'figure' => 'Figura: '.$value,
                'operator' => 'Operatore: '.$value,
                'procedure' => 'Stato procedura: '.$value,
                default => '',
            })
            ->filter(fn ($label) => $label !== '')
            ->values();
    @endphp
    @if($filters->isNotEmpty())
        <p class="muted" style="margin-top:4px;">
            Filtri export: {{ $filters->implode(' | ') }}
        </p>
    @endif
    @php
        $mappedPeople = collect($processes ?? [])
            ->map(function ($process) {
                return [
                    'full_name' => trim((string) ($process->operator_name ?? '')),
                    'role' => trim((string) ($process->owner_role ?? '')),
                    'function' => trim((string) ($process->functional_area ?? $process->area ?? '')),
                ];
            })
            ->filter(fn ($person) => $person['full_name'] !== '' || $person['role'] !== '' || $person['function'] !== '')
            ->unique(fn ($person) => mb_strtolower($person['full_name'].'|'.$person['role'].'|'.$person['function']))
            ->values();
    @endphp
    <h3 style="margin-top:14px;">Processi mappati da / riferiti a</h3>
    <table class="people-grid">
        <thead>
            <tr>
                <th>Nome e cognome</th>
                <th>Figura di riferimento</th>
                <th>Reparto di riferimento</th>
            </tr>
        </thead>
        <tbody>
            @forelse($mappedPeople as $person)
                <tr>
                    <td>{{ $person['full_name'] !== '' ? $person['full_name'] : '-' }}</td>
                    <td>{{ $person['role'] !== '' ? $person['role'] : '-' }}</td>
                    <td>{{ $person['function'] !== '' ? $person['function'] : '-' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="3">Nessuna anagrafica operatore disponibile.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @php
        $isCompactMode = ($export_mode ?? 'full') === 'compact';
        $formatCell = function ($value, ?int $maxChars = null): string {
            $text = trim((string) ($value ?? ''));
            if ($text === '') {
                return '-';
            }

            $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
            $parts = preg_split('/(?<=[\.\!\?])\s+/u', $text) ?: [$text];
            $text = implode("\n", array_filter(array_map('trim', $parts), fn ($part) => $part !== ''));

            if (is_int($maxChars) && $maxChars > 0 && mb_strlen($text) > $maxChars) {
                $text = rtrim(mb_substr($text, 0, $maxChars - 1))."…\n[Testo ridotto per impaginazione PDF]";
            }

            return $text;
        };
    @endphp

    @forelse ($processes as $index => $process)
        <div class="{{ !empty($for_pdf) && $index > 0 ? 'process-page' : '' }}">
        <div class="section">
            <h3>{{ $index + 1 }}. {{ $process->name }}</h3>
            <p class="muted" style="margin:0 0 8px 0;">
                Cliente: {{ $project->client?->company_name ?? '-' }} | Operatore procedura: {{ $process->operator_name ?: '-' }}
            </p>
            <table class="grid">
                <tr><td class="label">Tipo scheda</td><td class="value">{{ ($process->kind ?? 'process') === 'procedure' ? 'Procedura' : 'Processo' }}</td></tr>
                <tr><td class="label">Codice</td><td class="value">{{ $process->code ?: '-' }}</td></tr>
                <tr><td class="label">Processo padre</td><td class="value">{{ (($process->kind ?? 'process') === 'procedure') ? (($process->parentProcess?->code ?: '-') . ' - ' . ($process->parentProcess?->name ?: '-')) : '-' }}</td></tr>
                <tr><td class="label">Cliente</td><td class="value">{{ $project->client?->company_name ?? '-' }}</td></tr>
                <tr><td class="label">Operatore</td><td class="value">{{ $process->operator_name ?: '-' }}</td></tr>
                <tr><td class="label">Figura di riferimento</td><td class="value">{{ $process->owner_role ?: 'Non specificato' }}</td></tr>
                <tr><td class="label">Reparto di riferimento</td><td class="value">{{ $process->functional_area ?: $process->area ?: 'Non specificato' }}</td></tr>
                <tr><td class="label">Area geografica</td><td class="value">{{ $formatCell($process->geographic_area, $isCompactMode ? 500 : null) }}</td></tr>
                @if(!$isCompactMode)
                    <tr><td class="label">Target clienti</td><td class="value">{{ $formatCell($process->target_customers) }}</td></tr>
                    <tr><td class="label">Richieste</td><td class="value">{{ $formatCell($process->requests_summary) }}</td></tr>
                    <tr><td class="label">Compiti piu` ricorrenti</td><td class="value">{{ $formatCell($process->recurring_tasks) }}</td></tr>
                    <tr><td class="label">Cosa attiva il processo?</td><td class="value">{{ $formatCell($process->trigger_event) }}</td></tr>
                    <tr><td class="label">Chi e` coinvolto in ciascuno step?</td><td class="value">{{ $formatCell($process->participants_by_step) }}</td></tr>
                @endif
                <tr><td class="label">Quali strumenti o software vengono usati?</td><td class="value">{{ $formatCell($process->tools_used, $isCompactMode ? 1000 : null) }}</td></tr>
                @if(!$isCompactMode)
                    <tr><td class="label">Quali documenti/moduli si compilano?</td><td class="value">{{ $formatCell($process->documents_modules) }}</td></tr>
                @endif
                <tr><td class="label">Quali sono criticita` frequenti?</td><td class="value">{{ $formatCell($process->criticalities, $isCompactMode ? 1200 : null) }}</td></tr>
                <tr><td class="label">Cosa puo` essere migliorato nel processo?</td><td class="value">{{ $formatCell($process->improvement_opportunities, $isCompactMode ? 1200 : null) }}</td></tr>
                <tr><td class="label">Descrizione processo / obiettivo</td><td class="value">{{ $formatCell($process->description, $isCompactMode ? 1200 : null) }}</td></tr>
                @if(!$isCompactMode)
                    <tr><td class="label">Input del processo</td><td class="value">{{ $formatCell($process->input_description) }}</td></tr>
                    <tr><td class="label">Output del processo</td><td class="value">{{ $formatCell($process->output_description) }}</td></tr>
                @endif
                <tr><td class="label">Processo centralizzato</td><td class="value">{{ $process->is_centralized ? 'Si' : 'No' }}</td></tr>
                <tr><td class="label">Procedura scritta</td><td class="value">{{ $process->has_written_procedure ?: '-' }}</td></tr>
                <tr><td class="label">Osservazioni consulente</td><td class="value">{{ $formatCell($process->consultant_observations, $isCompactMode ? 1200 : null) }}</td></tr>
            </table>
        </div>
        </div>
    @empty
        <div class="section">
            <p>Nessun processo registrato.</p>
        </div>
    @endforelse
@include('partials.software-footer')
</body>
</html>

