<?php

namespace App\Services\ProcessMapping;

use App\Models\ClientOperator;
use App\Models\ProcessMap;
use App\Models\Project;
use Illuminate\Support\Collection;

class HoldingOrgChartContextBuilder
{
    private const HOLDING_NAME = 'Gruppo DBR (Holding)';

    /** @var array<string, string> */
    private const COMPANIES = [
        'DBR' => 'DBR APPALTI S.R.L.',
        'FBI' => 'FBA COSTRUZIONI SRL (FBI)',
        '2F' => 'DUEFFE APPALTI SRL (2F)',
    ];

    /** @var array<string, string> */
    private const DEPT_LABELS = [
        'CGE' => 'CGE — Contabilità e Amministrazione Generale',
        'CCA' => 'CCA — Contabilità Cantieri',
        'UGA' => 'UGA — Ufficio Gare e Appalti',
        'GOC' => 'GOC — Gestione Operativa Cantieri',
        'TEC' => 'TEC — Ufficio Tecnico e Commesse',
        'SIC' => 'SIC — Sicurezza e Compliance',
        'RES' => 'RES — Restauri e Scavi',
        'PRG' => 'PRG — Progettazione e Pratiche Edilizie',
        'TES' => 'TES — Tesoreria e Rapporti Bancari',
        'DIR' => 'Direzione',
        'GEN' => 'Altre funzioni',
    ];

    /** @var array<string, list<string>> */
    private const OPERATOR_COMPANY_HINTS = [
        'raffaella lupoli' => ['DBR', 'FBI', '2F'],
        'gaia battino' => ['DBR', 'FBI', '2F'],
        'federica trianni' => ['DBR', 'FBI', '2F'],
        'francesca castaldo' => ['DBR', '2F'],
        'nicola bellavista' => ['DBR', 'FBI'],
        'marco aprea' => ['DBR', 'FBI'],
        'michele pulpito' => ['DBR', 'FBI'],
        'alberto picciarelli' => ['DBR', 'FBI'],
        'piero dell\'erba' => ['FBI'],
        'francesco d\'arcangelo' => ['DBR'],
        'domenico strada' => ['DBR'],
        'fabio de bartolomeo' => ['DBR', 'FBI', '2F'],
        'alessandra de bartolomeo' => ['DBR', 'FBI', '2F'],
        'alessandro de bartolomeo' => ['DBR', 'FBI'],
        'invidia gianluca' => ['DBR', 'FBI'],
    ];

    public function build(Project $project): array
    {
        $project->loadMissing([
            'client:id,company_name',
            'processes:id,project_id,kind,code,name,operator_name,functional_area,owner_role,description,criticalities,client_operator_id,area',
        ]);

        $allOperators = $project->client
            ? $project->client->operators()->orderBy('full_name')->get()
            : collect();

        $operators = $this->mergeDuplicateOperators($allOperators);

        $operatorIdToKey = [];
        foreach ($allOperators as $operator) {
            $operatorIdToKey[$operator->id] = $this->canonicalNameKey($operator->full_name);
        }

        $processesByOperator = $this->groupProcessesByOperator($project->processes, $operatorIdToKey);

        $companiesTree = $this->buildCompaniesTree($operators, $processesByOperator);

        $operatorPayload = [];
        foreach ($operators as $operator) {
            $key = $this->canonicalNameKey($operator->full_name);
            $mapped = $processesByOperator[$key] ?? [];

            $operatorPayload[] = [
                'full_name' => $operator->full_name,
                'role' => $operator->role,
                'department' => $operator->department,
                'is_active' => (bool) $operator->is_active,
                'companies' => $this->inferCompanies($operator, $mapped),
                'mapped_processes_count' => count($mapped),
                'mapped_processes' => $mapped,
                'real_work_summary' => $this->summarizeRealWork($mapped, (string) $operator->role),
            ];
        }

        return [
            'holding_structure' => [
                'holding_name' => self::HOLDING_NAME,
                'companies' => array_values(self::COMPANIES),
                'layout' => 'Holding -> Amministratore gruppo -> 3 società affiancate -> reparti -> persone',
            ],
            'holding_leader' => $this->resolveHoldingLeader($operators),
            'companies_tree' => $companiesTree,
            'company' => [
                'project_name' => $project->name,
                'client_name' => $project->client?->company_name,
                'cup_reference' => 'Mini PIA — Gruppo DBR/FBI/2F',
            ],
            'operators' => $operatorPayload,
            'generation_rules' => [
                'primary_source' => 'mappatura processi per società',
                'three_company_columns' => true,
                'no_transversal_column' => true,
                'duplicate_multi_company_operators' => true,
            ],
        ];
    }

    /**
     * @param  Collection<int, ClientOperator>  $operators
     * @param  array<string, list<array<string, mixed>>>  $processesByOperator
     * @return array<string, array{label: string, departments: list<array<string, mixed>>}>
     */
    private function buildCompaniesTree(Collection $operators, array $processesByOperator): array
    {
        /** @var array<string, array<string, array{code: string, name: string, operators: array<string, array<string, mixed>>}>> $tree */
        $tree = [];
        foreach (array_keys(self::COMPANIES) as $companyKey) {
            $tree[$companyKey] = [];
        }

        foreach ($operators as $operator) {
            $key = $this->canonicalNameKey($operator->full_name);
            $mapped = $processesByOperator[$key] ?? [];
            $companies = $this->inferCompanies($operator, $mapped);
            $deptBuckets = $this->bucketOperatorByDepartments($operator, $mapped);

            foreach ($companies as $companyKey) {
                if (! isset($tree[$companyKey])) {
                    continue;
                }

                foreach ($deptBuckets as $deptCode => $deptLabel) {
                    $tree[$companyKey][$deptCode] ??= [
                        'code' => $deptCode,
                        'name' => $deptLabel,
                        'operators' => [],
                    ];

                    $personKey = $key.'@'.$companyKey;
                    if (isset($tree[$companyKey][$deptCode]['operators'][$personKey])) {
                        continue;
                    }

                    $tree[$companyKey][$deptCode]['operators'][$personKey] = [
                        'full_name' => $this->displayName($operator->full_name),
                        'role' => $operator->role,
                        'display_role' => $this->buildDisplayRole($operator, $mapped),
                        'process_codes' => $this->formatProcessCodes($mapped),
                        'mapped_processes_count' => count($mapped),
                    ];
                }
            }
        }

        $result = [];
        foreach (self::COMPANIES as $companyKey => $label) {
            $departments = array_values($tree[$companyKey] ?? []);
            foreach ($departments as &$department) {
                $department['operators'] = array_values($department['operators'] ?? []);
            }
            unset($department);

            $result[$companyKey] = [
                'label' => $label,
                'departments' => $departments,
            ];
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $mapped
     * @return array<string, string> deptCode => deptLabel
     */
    private function bucketOperatorByDepartments(ClientOperator $operator, array $mapped): array
    {
        if ($mapped === []) {
            $code = $this->departmentCodeFromText((string) $operator->department);

            return [$code => self::DEPT_LABELS[$code] ?? self::DEPT_LABELS['GEN']];
        }

        $buckets = [];
        foreach ($mapped as $process) {
            $code = $this->departmentCodeFromProcess($process);
            $buckets[$code] = self::DEPT_LABELS[$code] ?? self::DEPT_LABELS['GEN'];
        }

        return $buckets;
    }

    /**
     * @param  array<string, mixed>  $process
     */
    private function departmentCodeFromProcess(array $process): string
    {
        $code = strtoupper((string) ($process['code'] ?? ''));
        if (preg_match('/^([A-Z]{2,3})\b/', $code, $matches)) {
            $prefix = $matches[1];
            if (isset(self::DEPT_LABELS[$prefix])) {
                return $prefix;
            }
        }

        return $this->departmentCodeFromText((string) ($process['area'] ?? '').' '.(string) ($process['functional_area'] ?? ''));
    }

    private function departmentCodeFromText(string $text): string
    {
        $normalized = mb_strtolower($text);
        if (str_contains($normalized, 'sicurezz') || str_contains($normalized, 'rspp')) {
            return 'SIC';
        }
        if (str_contains($normalized, 'gare') || str_contains($normalized, 'commerc')) {
            return 'UGA';
        }
        if (str_contains($normalized, 'contabil') && str_contains($normalized, 'canti')) {
            return 'CCA';
        }
        if (str_contains($normalized, 'contabil') || str_contains($normalized, 'amminist')) {
            return 'CGE';
        }
        if (str_contains($normalized, 'restauri') || str_contains($normalized, 'scavi')) {
            return 'RES';
        }
        if (str_contains($normalized, 'progett') || str_contains($normalized, 'pratiche edil')) {
            return 'PRG';
        }
        if (str_contains($normalized, 'commess') || str_contains($normalized, 'tecnic') || str_contains($normalized, 'impiant')) {
            return 'TEC';
        }
        if (str_contains($normalized, 'canti') || str_contains($normalized, 'operativ')) {
            return 'GOC';
        }
        if (str_contains($normalized, 'direz')) {
            return 'DIR';
        }

        return 'GEN';
    }

    /**
     * @param  list<array<string, mixed>>  $mapped
     */
    private function buildDisplayRole(ClientOperator $operator, array $mapped): string
    {
        if ($mapped === []) {
            return (string) $operator->role;
        }

        $ownerRoles = array_values(array_unique(array_filter(array_map(
            fn (array $item): string => trim((string) ($item['owner_role'] ?? '')),
            $mapped
        ))));

        if ($ownerRoles !== []) {
            return implode(' · ', array_slice($ownerRoles, 0, 2));
        }

        return (string) $operator->role;
    }

    /**
     * @param  list<array<string, mixed>>  $mapped
     */
    private function formatProcessCodes(array $mapped): string
    {
        $codes = array_values(array_unique(array_filter(array_map(
            fn (array $item): string => (string) ($item['code'] ?? ''),
            $mapped
        ))));

        if ($codes === []) {
            return '';
        }

        if (count($codes) <= 4) {
            return implode(', ', $codes);
        }

        return implode(', ', array_slice($codes, 0, 4)).' +'.(count($codes) - 4);
    }

    /**
     * @param  Collection<int, ClientOperator>  $operators
     * @return Collection<int, ClientOperator>
     */
    private function mergeDuplicateOperators(Collection $operators): Collection
    {
        /** @var array<string, ClientOperator> $merged */
        $merged = [];

        foreach ($operators as $operator) {
            $key = $this->canonicalNameKey($operator->full_name);
            if (! isset($merged[$key])) {
                $merged[$key] = $operator;

                continue;
            }

            $existingScore = $this->operatorRichnessScore($merged[$key]);
            $candidateScore = $this->operatorRichnessScore($operator);
            if ($candidateScore > $existingScore) {
                $merged[$key] = $operator;
            }
        }

        return collect(array_values($merged))->sortBy('full_name')->values();
    }

    private function operatorRichnessScore(ClientOperator $operator): int
    {
        return mb_strlen((string) $operator->role)
            + mb_strlen((string) $operator->department)
            + ((bool) $operator->is_active ? 5 : 0);
    }

    private function displayName(string $fullName): string
    {
        return trim(preg_replace('/^(ing\.|dott\.ssa|dott\.|arch\.|geom\.|p\.i\.)\s+/iu', '', $fullName) ?? $fullName);
    }

    /**
     * @param  list<array<string, mixed>>  $mapped
     * @return list<string>
     */
    private function inferCompanies(ClientOperator $operator, array $mapped): array
    {
        $key = $this->canonicalNameKey($operator->full_name);
        if (isset(self::OPERATOR_COMPANY_HINTS[$key])) {
            return self::OPERATOR_COMPANY_HINTS[$key];
        }

        $roleDept = mb_strtolower((string) $operator->role.' '.(string) $operator->department);
        if (str_contains($roleDept, 'fbi') || str_contains($roleDept, 'fba costruzioni')) {
            return ['FBI'];
        }
        if (str_contains($roleDept, 'dueffe') || preg_match('/\b2f\b/', $roleDept)) {
            return ['2F'];
        }

        $hasRes = false;
        foreach ($mapped as $process) {
            $code = strtoupper((string) ($process['code'] ?? ''));
            if (str_starts_with($code, 'RES.')) {
                $hasRes = true;
            }
        }
        if ($hasRes && str_contains($roleDept, 'restauri')) {
            return ['FBI'];
        }

        return ['DBR'];
    }

    /**
     * @param  Collection<int, ProcessMap>  $processes
     * @param  array<int, string>  $operatorIdToKey
     * @return array<string, list<array<string, mixed>>>
     */
    private function groupProcessesByOperator(Collection $processes, array $operatorIdToKey): array
    {
        $byOperator = [];

        foreach ($processes as $process) {
            $key = '';
            if ($process->client_operator_id && isset($operatorIdToKey[$process->client_operator_id])) {
                $key = $operatorIdToKey[$process->client_operator_id];
            }
            if ($key === '') {
                $key = $this->canonicalNameKey((string) ($process->operator_name ?? ''));
            }
            if ($key === '') {
                continue;
            }
            $byOperator[$key] ??= [];
            $byOperator[$key][] = $this->mapProcess($process);
        }

        return $byOperator;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapProcess(ProcessMap $process): array
    {
        return [
            'kind' => $process->kind,
            'code' => $process->code,
            'name' => $process->name,
            'area' => $process->area,
            'functional_area' => $process->functional_area,
            'owner_role' => $process->owner_role,
            'description' => $process->description,
            'criticalities' => $process->criticalities,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $mapped
     */
    private function summarizeRealWork(array $mapped, string $role): string
    {
        if ($mapped === []) {
            return $role !== '' ? "Ruolo formale: {$role}" : 'Nessuna scheda processo collegata';
        }

        $codes = array_values(array_filter(array_map(
            fn (array $item): string => (string) ($item['code'] ?? ''),
            $mapped
        )));

        return $this->formatProcessCodes($mapped).($codes !== [] ? '' : '');
    }

    /**
     * @param  Collection<int, ClientOperator>  $operators
     * @return array{full_name: string, role: string, companies: list<string>}|null
     */
    private function resolveHoldingLeader(Collection $operators): ?array
    {
        foreach ($operators as $operator) {
            if ($this->canonicalNameKey($operator->full_name) !== 'fabio de bartolomeo') {
                continue;
            }

            $key = $this->canonicalNameKey($operator->full_name);

            return [
                'full_name' => $this->displayName($operator->full_name),
                'role' => 'Amministratore del Gruppo — DBR · FBA (FBI) · 2Effe',
                'companies' => self::OPERATOR_COMPANY_HINTS[$key] ?? ['DBR', 'FBI', '2F'],
            ];
        }

        return null;
    }

    private function canonicalNameKey(string $name): string
    {
        $normalized = mb_strtolower(trim(preg_replace('/\s+/', ' ', $name) ?? $name));
        $normalized = preg_replace('/^(ing\.|dott\.ssa|dott\.|arch\.|geom\.|p\.i\.)\s+/iu', '', $normalized) ?? $normalized;

        return trim($normalized);
    }
}
