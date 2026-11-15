<?php

namespace App\Services\ProcessMapping;

use App\Models\ClientOperator;
use App\Models\ProcessMap;
use App\Models\Project;
use Illuminate\Support\Str;

class ListeningProcessImporter
{
    private const BATCH_TAG = 'ASCOLTO_FABIO_2026_06';

    /** @var array<string, int|string> */
    private const OPERATOR_ALIASES = [
        'fabio de bartolomeo' => 1,
        'francesca castaldo' => 14,
        "francesco d'arcangelo" => 16,
        'raffaella lupoli' => 15,
        'gaia battino' => 10,
        'dott.ssa gaia battino' => 10,
    ];

    /** @var array<string, array<string, mixed>> */
    private const PARENT_STUBS = [
        'CCA.P01' => [
            'kind' => 'process',
            'code' => 'CCA.P01',
            'area' => 'amministrazione',
            'name' => 'Contabilità Cantieri',
            'operator_name' => 'Francesca Castaldo',
            'owner_role' => 'Contabile Cantieri',
            'functional_area' => 'Contabilità Cantieri',
            'description' => 'Macro-processo contabilità di cantiere: DDT, fatture, presenze, SAL e subappalti infragruppo.',
            'has_written_procedure' => 'partial',
            'is_centralized' => false,
        ],
    ];

    /**
     * @return array{inserted: int, skipped: int, updated_operator: bool, total: int, codes: list<string>}
     */
    public function import(Project $project, ?string $jsonPath = null): array
    {
        $path = $jsonPath ?? database_path('data/fabio_de_bartolomeo_listening.json');
        $payload = json_decode((string) file_get_contents($path), true);
        if (! is_array($payload) || ! is_array($payload['records'] ?? null)) {
            throw new \InvalidArgumentException('File ascolto non valido: '.$path);
        }

        $records = $payload['records'];
        $existingCodes = ProcessMap::query()
            ->where('project_id', $project->id)
            ->whereNotNull('code')
            ->pluck('code')
            ->map(fn ($c) => strtoupper((string) $c))
            ->flip()
            ->all();

        $inserted = 0;
        $skipped = 0;
        $insertedCodes = [];

        $processes = array_values(array_filter($records, fn (array $r): bool => ($r['kind'] ?? '') === 'process'));
        $procedures = array_values(array_filter($records, fn (array $r): bool => ($r['kind'] ?? '') === 'procedure'));

        foreach ([...$processes, ...$procedures] as $record) {
            $code = strtoupper((string) ($record['code'] ?? ''));
            if ($code === '' || isset($existingCodes[$code])) {
                $skipped++;

                continue;
            }

            $parentCode = isset($record['parent_code']) ? strtoupper((string) $record['parent_code']) : null;
            if ($parentCode && ! isset($existingCodes[$parentCode])) {
                $this->ensureParentStub($project, $parentCode, $existingCodes);
            }

            $operator = $this->resolveOperator($project, (string) ($record['operator_name'] ?? ''));
            $parentId = null;
            if ($parentCode) {
                $parent = ProcessMap::query()
                    ->where('project_id', $project->id)
                    ->where('code', $parentCode)
                    ->first();
                $parentId = $parent?->id;
            }

            $nextNumber = (int) ProcessMap::query()
                ->where('project_id', $project->id)
                ->max('process_number') + 1;

            ProcessMap::query()->create([
                'project_id' => $project->id,
                'process_number' => $nextNumber,
                'org_chart_id' => 4,
                'client_operator_id' => $operator?->id,
                'kind' => (string) ($record['kind'] ?? 'procedure'),
                'code' => $code,
                'parent_process_id' => $parentId,
                'area' => (string) ($record['area'] ?? 'amministrazione'),
                'name' => (string) ($record['name'] ?? $code),
                'operator_name' => (string) ($record['operator_name'] ?? $operator?->full_name ?? 'Non specificato'),
                'functional_area' => (string) ($record['functional_area'] ?? $operator?->department ?? 'Non specificato'),
                'geographic_area' => (string) ($record['geographic_area'] ?? 'Puglia — sede gruppo e cantieri'),
                'target_customers' => (string) ($record['target_customers'] ?? 'Non specificato'),
                'requests_summary' => (string) ($record['requests_summary'] ?? 'Non specificato'),
                'recurring_tasks' => (string) ($record['recurring_tasks'] ?? 'Non specificato'),
                'trigger_event' => (string) ($record['trigger_event'] ?? 'Non specificato'),
                'participants_by_step' => (string) ($record['participants_by_step'] ?? 'Non specificato'),
                'documents_modules' => (string) ($record['documents_modules'] ?? 'Non specificato'),
                'improvement_opportunities' => (string) ($record['improvement_opportunities'] ?? 'Non specificato'),
                'description' => (string) ($record['description'] ?? $record['name'] ?? $code),
                'owner_role' => (string) ($record['owner_role'] ?? $operator?->role ?? 'Non specificato'),
                'has_written_procedure' => (string) ($record['has_written_procedure'] ?? 'no'),
                'input_description' => (string) ($record['input_description'] ?? 'Non specificato'),
                'output_description' => (string) ($record['output_description'] ?? 'Non specificato'),
                'tools_used' => (string) ($record['tools_used'] ?? 'Non specificato'),
                'criticalities' => (string) ($record['criticalities'] ?? 'Non specificato'),
                'is_centralized' => (bool) ($record['is_centralized'] ?? false),
                'consultant_observations' => trim(
                    ((string) ($record['consultant_observations'] ?? 'Non specificato')).' ['.self::BATCH_TAG.']'
                ),
            ]);

            $existingCodes[$code] = true;
            $insertedCodes[] = $code;
            $inserted++;
        }

        $updatedOperator = $this->updateFabioLeadershipProfile($project);

        return [
            'inserted' => $inserted,
            'skipped' => $skipped,
            'updated_operator' => $updatedOperator,
            'total' => count($records),
            'codes' => $insertedCodes,
        ];
    }

    /**
     * @param  array<string, true>  $existingCodes
     */
    private function ensureParentStub(Project $project, string $parentCode, array &$existingCodes): void
    {
        if (isset($existingCodes[$parentCode]) || ! isset(self::PARENT_STUBS[$parentCode])) {
            return;
        }

        $stub = self::PARENT_STUBS[$parentCode];
        $operator = $this->resolveOperator($project, (string) ($stub['operator_name'] ?? ''));
        $nextNumber = (int) ProcessMap::query()
            ->where('project_id', $project->id)
            ->max('process_number') + 1;

        ProcessMap::query()->create([
            'project_id' => $project->id,
            'process_number' => $nextNumber,
            'org_chart_id' => 4,
            'client_operator_id' => $operator?->id,
            'kind' => 'process',
            'code' => $parentCode,
            'parent_process_id' => null,
            'area' => (string) ($stub['area'] ?? 'amministrazione'),
            'name' => (string) ($stub['name'] ?? $parentCode),
            'operator_name' => (string) ($stub['operator_name'] ?? 'Non specificato'),
            'functional_area' => (string) ($stub['functional_area'] ?? 'Non specificato'),
            'geographic_area' => 'Puglia — sede gruppo e cantieri',
            'target_customers' => 'Interni: gruppo DBR, FBA, 2Effe',
            'requests_summary' => 'Non specificato',
            'recurring_tasks' => 'Non specificato',
            'trigger_event' => 'Non specificato',
            'participants_by_step' => 'Non specificato',
            'documents_modules' => 'Non specificato',
            'improvement_opportunities' => 'Non specificato',
            'description' => (string) ($stub['description'] ?? $stub['name'] ?? $parentCode),
            'owner_role' => (string) ($stub['owner_role'] ?? 'Non specificato'),
            'has_written_procedure' => (string) ($stub['has_written_procedure'] ?? 'no'),
            'input_description' => 'Non specificato',
            'output_description' => 'Non specificato',
            'tools_used' => 'Non specificato',
            'criticalities' => 'Non specificato',
            'is_centralized' => (bool) ($stub['is_centralized'] ?? false),
            'consultant_observations' => 'Stub parent creato per collegamento procedure. ['.self::BATCH_TAG.']',
        ]);

        $existingCodes[$parentCode] = true;
    }

    private function resolveOperator(Project $project, string $operatorName): ?ClientOperator
    {
        $name = trim($operatorName);
        if ($name === '') {
            return null;
        }

        $key = $this->canonicalNameKey($name);
        if (isset(self::OPERATOR_ALIASES[$key])) {
            $target = self::OPERATOR_ALIASES[$key];
            if (is_int($target)) {
                return ClientOperator::query()->find($target);
            }
        }

        foreach (preg_split('/\/|,| e /iu', $name) ?: [] as $part) {
            $partKey = $this->canonicalNameKey(trim($part));
            if (isset(self::OPERATOR_ALIASES[$partKey])) {
                $target = self::OPERATOR_ALIASES[$partKey];
                if (is_int($target)) {
                    return ClientOperator::query()->find($target);
                }
            }
        }

        if (! $project->client) {
            return null;
        }

        return $project->client->operators()
            ->whereRaw('LOWER(full_name) = ?', [$key])
            ->first()
            ?? $project->client->operators()
                ->whereRaw('LOWER(full_name) LIKE ?', ['%'.$key.'%'])
                ->first();
    }

    private function updateFabioLeadershipProfile(Project $project): bool
    {
        if (! $project->client) {
            return false;
        }

        $fabio = $project->client->operators()
            ->whereRaw('LOWER(full_name) LIKE ?', ['%fabio de bartolomeo%'])
            ->orderByRaw("CASE WHEN LOWER(full_name) = 'fabio de bartolomeo' THEN 0 ELSE 1 END")
            ->first();

        if (! $fabio) {
            return false;
        }

        $fabio->update([
            'role' => 'Amministratore del Gruppo — DBR · FBA (FBI) · 2Effe',
            'department' => 'Direzione — Coordinamento holding e tesoreria',
            'notes' => trim(
                ((string) ($fabio->notes ?? '')).' Ascolto PAN4A giugno 2026: coordinatore apicale del gruppo; tesoreria multi-banca; strategia SOA; governance premiante.'
            ),
            'is_active' => true,
        ]);

        return true;
    }

    private function canonicalNameKey(string $fullName): string
    {
        $clean = trim(preg_replace('/^(ing\.|dott\.ssa|dott\.|arch\.|geom\.|p\.i\.)\s+/iu', '', $fullName) ?? $fullName);

        return Str::lower(preg_replace('/\s+/', ' ', $clean) ?? $clean);
    }
}
