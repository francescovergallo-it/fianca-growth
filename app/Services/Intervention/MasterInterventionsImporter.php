<?php

namespace App\Services\Intervention;

use App\Models\Intervention;
use App\Models\ProcessMap;
use App\Models\Project;
use App\Services\InterventionGeneratorService;
use Illuminate\Support\Carbon;

class MasterInterventionsImporter
{
    private const BATCH = 'MASTER_IMPORT_2026_04';

    /** @var array<string, int> */
    private const HORIZON_LEVEL = [
        'immediate' => 1,
        'short' => 2,
        'medium' => 3,
        'structural' => 4,
    ];

    /** @var array<string, int> */
    private const HORIZON_DAYS = [
        'immediate' => 15,
        'short' => 30,
        'medium' => 90,
        'structural' => 180,
    ];

    /** @var array<string, string> */
    private const AREA_LABELS = [
        'CGE' => 'Contabilità e Amministrazione Generale',
        'CCA' => 'Contabilità Cantieri',
        'UGA' => 'Ufficio Gare e Appalti',
        'GOC' => 'Gestione Operativa Cantieri',
        'TEC' => 'Ufficio Tecnico e Commesse',
        'SIC' => 'Sicurezza e Compliance',
        'RES' => 'Restauri e Scavi',
        'PRG' => 'Progettazione e Pratiche Edilizie',
        'GEN' => 'Altre funzioni',
        'TES' => 'Tesoreria e Rapporti Bancari',
        'DIR' => 'Direzione — Strategia e Governance',
    ];

    /**
     * @return array{inserted: int, skipped: int, total: int, batch: string}
     */
    public function import(Project $project, ?string $jsonPath = null): array
    {
        $path = $jsonPath ?? database_path('data/master_intervention_priorities.json');
        $payload = json_decode((string) file_get_contents($path), true);
        if (! is_array($payload) || ! is_array($payload['priorities'] ?? null)) {
            throw new \InvalidArgumentException('File priorità non valido: '.$path);
        }

        $batch = (string) ($payload['batch'] ?? self::BATCH);

        return $this->importPayload($project, $payload['priorities'], $batch);
    }

    /**
     * @param  list<array<string, mixed>>  $priorities
     * @return array{inserted: int, skipped: int, total: int, batch: string}
     */
    public function importPayload(Project $project, array $priorities, string $batch = self::BATCH): array
    {
        $processesByCode = ProcessMap::query()
            ->where('project_id', $project->id)
            ->get(['code', 'operator_name', 'functional_area'])
            ->keyBy(fn (ProcessMap $p): string => strtoupper((string) $p->code));

        $inserted = 0;
        $skipped = 0;

        foreach ($priorities as $item) {
            if (! is_array($item)) {
                continue;
            }

            $code = strtoupper(trim((string) ($item['code'] ?? '')));
            $title = trim((string) ($item['intervention'] ?? ''));
            $horizon = (string) ($item['horizon'] ?? 'medium');
            $impact = trim((string) ($item['impact'] ?? ''));
            $sequence = (int) ($item['n'] ?? 0);

            if ($code === '' || $title === '') {
                $skipped++;

                continue;
            }

            $exists = Intervention::query()
                ->where('project_id', $project->id)
                ->where('process_codes', $code)
                ->where('title', $title)
                ->where('rationale', 'like', '%'.$batch.'%')
                ->exists();

            if ($exists) {
                $skipped++;

                continue;
            }

            $areaCode = $this->areaCodeFromProcessCode($code);
            $process = $processesByCode->get($code);
            $priorityLevel = self::HORIZON_LEVEL[$horizon] ?? 3;
            $days = self::HORIZON_DAYS[$horizon] ?? 90;

            Intervention::query()->create([
                'project_id' => $project->id,
                'sequence_number' => $sequence > 0 ? $sequence : ($inserted + $skipped + 1),
                'process_codes' => $code,
                'priority_level' => $priorityLevel,
                'functional_area' => (string) ($process?->functional_area ?: (self::AREA_LABELS[$areaCode] ?? $areaCode)),
                'area_code' => $areaCode,
                'operator_name' => $process?->operator_name,
                'title' => $title,
                'body' => $impact !== '' ? $impact : 'Vedere scheda processo '.$code,
                'rationale' => ($impact !== '' ? $impact : 'Scheda '.$code).' ['.$batch.']',
                'deadline_date' => Carbon::today()->addDays($days),
                'status' => 'confirmed',
                'priority_overridden' => false,
                'source' => 'manual',
                'ai_confidence' => null,
                'ai_generated_at' => null,
            ]);
            $inserted++;
        }

        app(InterventionGeneratorService::class)->resequenceProject($project->id);

        return [
            'inserted' => $inserted,
            'skipped' => $skipped,
            'total' => count($priorities),
            'batch' => $batch,
        ];
    }

    private function areaCodeFromProcessCode(string $code): string
    {
        if (preg_match('/^([A-Z]{2,3})\b/', $code, $matches)) {
            $prefix = $matches[1];
            if (isset(self::AREA_LABELS[$prefix])) {
                return $prefix;
            }
        }

        return 'GEN';
    }
}
