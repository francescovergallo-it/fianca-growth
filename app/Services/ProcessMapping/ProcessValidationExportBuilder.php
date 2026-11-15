<?php

namespace App\Services\ProcessMapping;

use App\Models\ClientOperator;
use App\Models\ProcessMap;
use App\Models\Project;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ProcessValidationExportBuilder
{
    /**
     * @return array{
     *     project: Project,
     *     operator: ClientOperator,
     *     owned_processes: Collection<int, ProcessMap>,
     *     owned_procedures: Collection<int, ProcessMap>,
     *     outgoing_integrations: array<int, array<string, mixed>>,
     *     incoming_integrations: array<int, array<string, mixed>>,
     *     related_operators: array<int, array<string, mixed>>,
     *     generated_at: string
     * }
     */
    public function build(Project $project, ClientOperator $operator): array
    {
        $project->loadMissing('client:id,company_name');

        $allProcesses = ProcessMap::query()
            ->where('project_id', $project->id)
            ->with([
                'clientOperator:id,full_name,role,department',
                'parentProcess:id,name,code,kind',
            ])
            ->orderBy('kind')
            ->orderBy('code')
            ->orderBy('id')
            ->get();

        $allOperators = $project->client
            ? $project->client->operators()->orderBy('full_name')->get()
            : collect();

        $owned = $allProcesses->filter(fn (ProcessMap $process): bool => $this->processBelongsToOperator($process, $operator));

        $ownedProcesses = $owned->filter(fn (ProcessMap $process): bool => ($process->kind ?? 'process') === 'process')->values();
        $ownedProcedures = $owned->filter(fn (ProcessMap $process): bool => ($process->kind ?? 'process') === 'procedure')->values();

        $outgoing = $this->resolveOutgoingIntegrations($owned, $operator, $allOperators);
        $incoming = $this->resolveIncomingIntegrations($allProcesses, $operator, $allOperators);

        $relatedOperatorIds = collect($outgoing)
            ->pluck('counterpart_operator_id')
            ->merge(collect($incoming)->pluck('source_operator_id'))
            ->filter()
            ->unique()
            ->values();

        $relatedOperators = $allOperators
            ->filter(fn (ClientOperator $item): bool => $relatedOperatorIds->contains($item->id))
            ->map(fn (ClientOperator $item): array => [
                'id' => $item->id,
                'full_name' => $item->full_name,
                'role' => $item->role,
                'department' => $item->department,
            ])
            ->values()
            ->all();

        return [
            'project' => $project,
            'operator' => $operator,
            'owned_processes' => $ownedProcesses,
            'owned_procedures' => $ownedProcedures,
            'outgoing_integrations' => $outgoing,
            'incoming_integrations' => $incoming,
            'related_operators' => $relatedOperators,
            'generated_at' => now()->format('Y-m-d H:i'),
        ];
    }

    /**
     * @return Collection<int, ClientOperator>
     */
    public function resolveOperatorsForExport(Project $project): Collection
    {
        if (! $project->client) {
            return collect();
        }

        $operators = $project->client->operators()->orderBy('full_name')->get();

        $processOperatorIds = ProcessMap::query()
            ->where('project_id', $project->id)
            ->whereNotNull('client_operator_id')
            ->distinct()
            ->pluck('client_operator_id');

        return $operators
            ->filter(fn (ClientOperator $operator): bool => $operator->is_active || $processOperatorIds->contains($operator->id))
            ->values();
    }

    public function slugForOperator(ClientOperator $operator): string
    {
        $slug = Str::slug($operator->full_name, '_');

        return $slug !== '' ? $slug : 'operatore_'.$operator->id;
    }

    private function processBelongsToOperator(ProcessMap $process, ClientOperator $operator): bool
    {
        if ((int) $process->client_operator_id === (int) $operator->id) {
            return true;
        }

        $operatorName = trim((string) ($process->clientOperator?->full_name ?: $process->operator_name ?: ''));

        return $operatorName !== '' && $this->namesMatch($operatorName, $operator->full_name);
    }

    /**
     * @param  Collection<int, ProcessMap>  $owned
     * @param  Collection<int, ClientOperator>  $allOperators
     * @return array<int, array<string, mixed>>
     */
    private function resolveOutgoingIntegrations(Collection $owned, ClientOperator $operator, Collection $allOperators): array
    {
        $integrations = [];

        foreach ($owned as $process) {
            $participants = trim((string) ($process->participants_by_step ?? ''));
            if ($participants === '') {
                continue;
            }

            foreach ($allOperators as $counterpart) {
                if ((int) $counterpart->id === (int) $operator->id) {
                    continue;
                }

                if (! $this->textMentionsOperator($participants, $counterpart)) {
                    continue;
                }

                $integrations[] = [
                    'direction' => 'outgoing',
                    'process_id' => $process->id,
                    'process_code' => $process->code,
                    'process_name' => $process->name,
                    'process_kind' => $process->kind,
                    'owner_department' => $this->resolveProcessDepartment($process),
                    'participants_excerpt' => $this->extractMentionExcerpt($participants, $counterpart),
                    'counterpart_operator_id' => $counterpart->id,
                    'counterpart_name' => $counterpart->full_name,
                    'counterpart_role' => $counterpart->role,
                    'counterpart_department' => $counterpart->department,
                ];
            }
        }

        return $this->uniqueIntegrations($integrations);
    }

    /**
     * @param  Collection<int, ProcessMap>  $allProcesses
     * @param  Collection<int, ClientOperator>  $allOperators
     * @return array<int, array<string, mixed>>
     */
    private function resolveIncomingIntegrations(Collection $allProcesses, ClientOperator $operator, Collection $allOperators): array
    {
        $integrations = [];

        foreach ($allProcesses as $process) {
            if ($this->processBelongsToOperator($process, $operator)) {
                continue;
            }

            $participants = trim((string) ($process->participants_by_step ?? ''));
            if ($participants === '' || ! $this->textMentionsOperator($participants, $operator)) {
                continue;
            }

            $sourceOperator = $allOperators->first(fn (ClientOperator $item): bool => $this->processBelongsToOperator($process, $item));

            $integrations[] = [
                'direction' => 'incoming',
                'process_id' => $process->id,
                'process_code' => $process->code,
                'process_name' => $process->name,
                'process_kind' => $process->kind,
                'source_operator_id' => $sourceOperator?->id,
                'source_name' => $sourceOperator?->full_name ?: ($process->operator_name ?: 'Non assegnato'),
                'source_role' => $sourceOperator?->role ?: ($process->owner_role ?: '-'),
                'source_department' => $sourceOperator?->department ?: $this->resolveProcessDepartment($process),
                'participants_excerpt' => $this->extractMentionExcerpt($participants, $operator),
            ];
        }

        return $this->uniqueIntegrations($integrations);
    }

    /**
     * @param  array<int, array<string, mixed>>  $integrations
     * @return array<int, array<string, mixed>>
     */
    private function uniqueIntegrations(array $integrations): array
    {
        $seen = [];

        return collect($integrations)
            ->filter(function (array $item) use (&$seen): bool {
                $key = implode('|', [
                    (string) ($item['direction'] ?? ''),
                    (string) ($item['process_id'] ?? ''),
                    (string) ($item['counterpart_operator_id'] ?? $item['source_operator_id'] ?? ''),
                ]);

                if (isset($seen[$key])) {
                    return false;
                }

                $seen[$key] = true;

                return true;
            })
            ->values()
            ->all();
    }

    private function resolveProcessDepartment(ProcessMap $process): string
    {
        return trim((string) ($process->clientOperator?->department ?: $process->functional_area ?: $process->area ?: '-'));
    }

    private function textMentionsOperator(string $text, ClientOperator $operator): bool
    {
        $haystack = mb_strtolower($text);

        foreach ($this->nameAliases($operator->full_name) as $alias) {
            if ($alias !== '' && str_contains($haystack, $alias)) {
                return true;
            }
        }

        return false;
    }

    private function extractMentionExcerpt(string $text, ClientOperator $operator, int $radius = 90): string
    {
        $lowerText = mb_strtolower($text);
        $position = null;

        foreach ($this->nameAliases($operator->full_name) as $alias) {
            if ($alias === '') {
                continue;
            }

            $found = mb_strpos($lowerText, $alias);
            if ($found !== false) {
                $position = $found;
                break;
            }
        }

        if ($position === null) {
            return mb_strlen($text) > 220 ? mb_substr($text, 0, 217).'…' : $text;
        }

        $start = max(0, $position - $radius);
        $excerpt = mb_substr($text, $start, ($radius * 2) + mb_strlen($operator->full_name));

        return trim(($start > 0 ? '…' : '').$excerpt.(($start + mb_strlen($excerpt)) < mb_strlen($text) ? '…' : ''));
    }

    /**
     * @return array<int, string>
     */
    private function nameAliases(string $fullName): array
    {
        $normalized = trim(preg_replace('/\s+/u', ' ', $fullName) ?? $fullName);
        $aliases = [mb_strtolower($normalized)];

        $withoutTitle = preg_replace('/^(geom\.|ing\.|dott\.|sig\.|sig\.ra|avv\.)\s+/iu', '', $normalized) ?? $normalized;
        if ($withoutTitle !== $normalized) {
            $aliases[] = mb_strtolower(trim($withoutTitle));
        }

        $parts = preg_split('/\s+/u', $withoutTitle) ?: [];
        if (count($parts) >= 2) {
            $aliases[] = mb_strtolower($parts[0]);
            $aliases[] = mb_strtolower($parts[count($parts) - 1]);
            $aliases[] = mb_strtolower($parts[0].' '.$parts[count($parts) - 1]);
        }

        return array_values(array_unique(array_filter($aliases, fn (string $alias): bool => mb_strlen($alias) >= 3)));
    }

    private function namesMatch(string $left, string $right): bool
    {
        $leftAliases = $this->nameAliases($left);
        $rightAliases = $this->nameAliases($right);

        foreach ($leftAliases as $leftAlias) {
            foreach ($rightAliases as $rightAlias) {
                if ($leftAlias === $rightAlias) {
                    return true;
                }
            }
        }

        return false;
    }
}
