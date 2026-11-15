<?php

namespace App\Services;

use App\DTOs\InterventionDTO;
use App\Models\Intervention;
use App\Models\ProcessMap;
use App\Models\Project;
use App\Services\Intervention\GenerationResult;
use App\Support\SecretSanitizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class InterventionGeneratorService
{
    private const AREA_LABELS = [
        'CGE' => 'Contabilità e Amministrazione Generale',
        'CCA' => 'Contabilità Cantieri',
        'UGA' => 'Ufficio Gare e Appalti',
        'GOC' => 'Gestione Operativa Cantieri',
        'TEC' => 'Ufficio Tecnico e Commesse',
        'SIC' => 'Sicurezza e Compliance',
        'RES' => 'Restauri e Scavi',
        'GEN' => 'Altre funzioni',
    ];

    private const URGENT_KEYWORDS = [
        'URGENTE', 'urgente', 'immediato', 'scadenza', 'già in atto', 'già accaduto',
        'legale', 'INPS', 'INAIL', 'sanzione', 'diffida', 'penale', 'PNRR',
        'obbligo', 'normativa', 'D.Lgs', 'rischio legale', 'denunzia',
    ];

    private ?string $lastErrorMessage = null;

    public function generateForProject(Project $project): GenerationResult
    {
        $this->lastErrorMessage = null;
        $maxPerProject = (int) config('interventions.max_per_project', 60);
        $maxPerArea = (int) config('interventions.max_per_area', 10);

        $preserved = Intervention::query()
            ->where('project_id', $project->id)
            ->where(function ($q): void {
                $q->whereIn('status', ['confirmed', 'in_progress', 'done'])
                    ->orWhere('source', 'manual');
            })
            ->count();

        $removed = Intervention::query()
            ->where('project_id', $project->id)
            ->where('status', 'proposed')
            ->where('source', 'ai')
            ->delete();

        $processes = ProcessMap::query()
            ->where('project_id', $project->id)
            ->orderBy('code')
            ->get([
                'id', 'code', 'name', 'functional_area', 'operator_name', 'area',
                'criticalities', 'consultant_observations', 'improvement_opportunities',
            ]);

        if ($processes->isEmpty()) {
            $this->lastErrorMessage = 'Nessuna scheda processo/procedura nel progetto.';

            return new GenerationResult(preserved: $preserved, removed: $removed);
        }

        $grouped = $this->groupProcessesByArea($processes);
        $dtos = [];
        $areaProgress = [];
        $errors = [];

        foreach ($grouped as $areaCode => $areaProcesses) {
            $areaLabel = self::AREA_LABELS[$areaCode] ?? $areaCode;
            $operatorName = $areaProcesses->pluck('operator_name')->filter()->first();

            $chunks = $areaProcesses->count() > 20
                ? $areaProcesses->chunk(10)
                : collect([$areaProcesses]);

            $areaCount = 0;
            foreach ($chunks as $chunk) {
                $items = $this->callGemini($areaCode, $areaLabel, (string) $operatorName, $chunk, $maxPerArea);
                if ($items === []) {
                    $errors[] = "{$areaCode}: nessun intervento generato";
                }
                foreach ($items as $item) {
                    if ($areaCount >= $maxPerArea) {
                        break 2;
                    }
                    $dtos[] = $item;
                    $areaCount++;
                }
            }

            $areaProgress[] = "{$areaCode} — {$areaLabel} ({$areaCount} interventi)";
        }

        if (count($dtos) > $maxPerProject) {
            $dtos = array_slice($dtos, 0, $maxPerProject);
        }

        $created = $this->persistInterventions($project->id, $dtos);
        $this->resequenceProject($project->id);

        $counts = Intervention::query()
            ->where('project_id', $project->id)
            ->where('source', 'ai')
            ->where('status', 'proposed')
            ->selectRaw('priority_level, COUNT(*) as total')
            ->groupBy('priority_level')
            ->pluck('total', 'priority_level')
            ->all();

        return new GenerationResult(
            created: $created,
            preserved: $preserved,
            removed: $removed,
            countsByLevel: [
                1 => (int) ($counts[1] ?? 0),
                2 => (int) ($counts[2] ?? 0),
                3 => (int) ($counts[3] ?? 0),
                4 => (int) ($counts[4] ?? 0),
            ],
            areaProgress: $areaProgress,
            errors: $errors,
        );
    }

    /**
     * @param  Collection<int, ProcessMap>  $processes
     * @return array<string, Collection<int, ProcessMap>>
     */
    private function groupProcessesByArea(Collection $processes): array
    {
        $grouped = [];
        foreach ($processes as $process) {
            $code = strtoupper((string) $process->code);
            $areaCode = 'GEN';
            if (preg_match('/^([A-Z]{2,3})\b/', $code, $m) && isset(self::AREA_LABELS[$m[1]])) {
                $areaCode = $m[1];
            } else {
                $areaCode = $this->areaCodeFromText((string) $process->area.' '.(string) $process->functional_area);
            }
            $grouped[$areaCode] ??= collect();
            $grouped[$areaCode]->push($process);
        }

        ksort($grouped);

        return $grouped;
    }

    private function areaCodeFromText(string $text): string
    {
        $t = mb_strtolower($text);
        if (str_contains($t, 'sicurezz') || str_contains($t, 'rspp')) {
            return 'SIC';
        }
        if (str_contains($t, 'gare') || str_contains($t, 'commerc')) {
            return 'UGA';
        }
        if (str_contains($t, 'contabil') && str_contains($t, 'canti')) {
            return 'CCA';
        }
        if (str_contains($t, 'contabil') || str_contains($t, 'amminist')) {
            return 'CGE';
        }
        if (str_contains($t, 'restauri') || str_contains($t, 'scavi')) {
            return 'RES';
        }
        if (str_contains($t, 'commess') || str_contains($t, 'tecnic')) {
            return 'TEC';
        }
        if (str_contains($t, 'canti') || str_contains($t, 'operativ')) {
            return 'GOC';
        }

        return 'GEN';
    }

    /**
     * @param  Collection<int, ProcessMap>  $processes
     * @return list<InterventionDTO>
     */
    private function callGemini(string $areaCode, string $areaLabel, string $operatorName, Collection $processes, int $maxInterventions): array
    {
        $payload = $processes->map(fn (ProcessMap $p): array => [
            'code' => $p->code,
            'name' => $p->name,
            'criticalities' => $p->criticalities,
            'consultant_observations' => $p->consultant_observations,
            'improvement_opportunities' => $p->improvement_opportunities,
        ])->values()->all();

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if (! is_string($json)) {
            return [];
        }

        $systemPrompt = 'Sei un senior consulente direzionale specializzato in analisi di processi aziendali. '
            .'Identifica interventi prioritari. Rispondi ESCLUSIVAMENTE con JSON valido senza markdown. '
            .'La risposta deve avere la chiave "interventions" con un array.';

        $userPrompt = <<<PROMPT
Analizza le schede del reparto "{$areaLabel}" (Operatore: {$operatorName}, Prefisso: {$areaCode}).

SCHEDE:
{$json}

Identifica al massimo {$maxInterventions} interventi prioritari.
Regole: non inventare dati; ignora "Non specificato"; aggrega criticità duplicate; titolo max 10 parole; rationale max 20 parole; body con max 4 bullet (uno per riga, max 12 parole).

JSON:
{"interventions":[{"process_codes":"...","priority_level":1,"title":"...","rationale":"...","body":"bullet\\nbullet","ai_confidence":85}]}
PROMPT;

        $apiKey = config('services.gemini.api_key');
        $model = config('services.gemini.model', 'gemini-2.5-flash');
        if (! $apiKey) {
            $this->lastErrorMessage = 'GEMINI_API_KEY non configurata.';

            return [];
        }

        try {
            $response = Http::timeout((int) config('interventions.ai_timeout', 120))
                ->withOptions(['verify' => $this->resolveSslVerify()])
                ->retry(1, 500)
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}", [
                    'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
                    'contents' => [['role' => 'user', 'parts' => [['text' => $userPrompt]]]],
                    'generationConfig' => [
                        'temperature' => 0.2,
                        'maxOutputTokens' => 4096,
                        'responseMimeType' => 'application/json',
                    ],
                ]);
        } catch (\Throwable $e) {
            Log::warning('Gemini interventions error', ['area' => $areaCode, 'message' => SecretSanitizer::sanitize($e->getMessage())]);

            return [];
        }

        if (! $response->ok()) {
            Log::warning('Gemini interventions HTTP error', ['area' => $areaCode, 'status' => $response->status()]);

            return [];
        }

        $text = data_get($response->json(), 'candidates.0.content.parts.0.text');
        if (! is_string($text)) {
            return [];
        }

        $cleaned = trim(preg_replace('/^```json\s*|\s*```$/m', '', trim($text)) ?? $text);
        $data = json_decode($cleaned, true);
        if (! is_array($data)) {
            preg_match('/\{.*\}/s', $cleaned, $matches);
            $data = json_decode($matches[0] ?? '{}', true);
        }

        $rows = is_array($data['interventions'] ?? null) ? $data['interventions'] : [];
        $functionalArea = self::AREA_LABELS[$areaCode] ?? $areaLabel;
        $dtos = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $title = trim((string) ($row['title'] ?? ''));
            $body = trim((string) ($row['body'] ?? ''));
            if ($title === '' || $body === '') {
                continue;
            }

            $priority = (int) ($row['priority_level'] ?? 2);
            $priority = max(1, min(4, $priority));
            $priority = $this->enforceUrgentPriority($priority, $processes);

            $dtos[] = new InterventionDTO(
                processCodes: substr((string) ($row['process_codes'] ?? ''), 0, 255),
                priorityLevel: $priority,
                functionalArea: $functionalArea,
                areaCode: $areaCode,
                operatorName: $operatorName !== '' ? $operatorName : null,
                title: $this->limitWords($title, 12),
                body: $this->normalizeBody($body),
                rationale: isset($row['rationale']) ? substr((string) $row['rationale'], 0, 500) : null,
                aiConfidence: max(0, min(100, (int) ($row['ai_confidence'] ?? 80))),
            );
        }

        return $dtos;
    }

    /**
     * @param  Collection<int, ProcessMap>  $processes
     */
    private function enforceUrgentPriority(int $priority, Collection $processes): int
    {
        if ($priority === 1) {
            return 1;
        }

        foreach ($processes as $process) {
            $text = (string) $process->criticalities;
            foreach (self::URGENT_KEYWORDS as $keyword) {
                if (str_contains($text, $keyword)) {
                    return 1;
                }
            }
        }

        return $priority;
    }

    /**
     * @param  list<InterventionDTO>  $dtos
     */
    private function persistInterventions(int $projectId, array $dtos): int
    {
        $now = now();
        $count = 0;

        foreach ($dtos as $dto) {
            Intervention::query()->create([
                'project_id' => $projectId,
                'sequence_number' => 0,
                'process_codes' => $dto->processCodes,
                'priority_level' => $dto->priorityLevel,
                'functional_area' => $dto->functionalArea,
                'area_code' => $dto->areaCode,
                'operator_name' => $dto->operatorName,
                'title' => $dto->title,
                'body' => $dto->body,
                'rationale' => $dto->rationale,
                'status' => 'proposed',
                'source' => 'ai',
                'ai_confidence' => $dto->aiConfidence,
                'ai_generated_at' => $now,
            ]);
            $count++;
        }

        return $count;
    }

    public function resequenceProject(int $projectId): void
    {
        $items = Intervention::query()
            ->where('project_id', $projectId)
            ->orderBy('priority_level')
            ->orderBy('sequence_number')
            ->orderBy('id')
            ->get(['id']);

        $seq = 1;
        foreach ($items as $item) {
            Intervention::query()->whereKey($item->id)->update(['sequence_number' => $seq++]);
        }
    }

    private function limitWords(string $text, int $max): string
    {
        $words = preg_split('/\s+/', trim($text)) ?: [];
        if (count($words) <= $max) {
            return trim($text);
        }

        return implode(' ', array_slice($words, 0, $max));
    }

    private function normalizeBody(string $body): string
    {
        $lines = array_values(array_filter(array_map(
            fn (string $line): string => $this->limitWords(trim(ltrim($line, '→- ')), 15),
            preg_split('/\r\n|\r|\n/', $body) ?: []
        )));

        return implode("\n", array_slice($lines, 0, 4));
    }

    private function resolveSslVerify(): bool
    {
        $sslVerify = config('services.gemini.ssl_verify');
        if ($sslVerify === null || $sslVerify === '') {
            return ! app()->environment('local');
        }

        return filter_var($sslVerify, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;
    }

    public function getLastErrorMessage(): ?string
    {
        return $this->lastErrorMessage;
    }
}
