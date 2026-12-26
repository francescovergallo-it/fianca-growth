<?php

namespace App\Services\Grants\Drafts;

use App\Models\ActionPlan;
use App\Models\Client;
use App\Models\ClientFinancial;
use App\Models\ClientSite;
use App\Models\GrantApplication;
use App\Models\GrantDraft;
use App\Models\InvestmentPlanItem;
use App\Models\Project;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Quello che Growth sa dell'azienda e del progetto, scritto per l'AI.
 *
 * Le note interne non entrano mai, e un dato di bilancio letto dall'AI e non
 * ancora confermato nemmeno: finirebbe in un documento per l'ente.
 */
class ProjectFacts
{
    private const MAX_ACTIONS = 40;

    public function for(GrantDraft $draft): string
    {
        return implode("\n", array_filter([
            $draft->client === null ? null : $this->client($draft->client),
            $draft->application === null ? null : $this->application($draft->application),
            $draft->project === null ? null : $this->project($draft->project),
        ]));
    }

    private function client(Client $client): string
    {
        $sites = $client->sites->map(fn (ClientSite $site): string => implode(', ', array_filter([
            $site->name, $site->city, $site->province, $site->region, $site->site_use,
        ])))->filter()->implode('; ');

        $financials = $client->financials->reject(fn (ClientFinancial $row): bool => $row->needsConfirmation())
            ->sortByDesc('year')->take(3)->map(fn (ClientFinancial $row): string => "{$row->year}: ".implode(', ', array_filter([
                $row->revenue === null ? null : 'ricavi '.$this->euro($row->revenue),
                $row->balance_sheet_total === null ? null : 'totale attivo '.$this->euro($row->balance_sheet_total),
                $row->employees_ula === null ? null : 'ULA '.str_replace('.', ',', (string) $row->employees_ula),
            ])))->implode('; ');

        return $this->lines('IMPRESA', [
            'Ragione sociale' => $client->company_name,
            'Forma giuridica' => $client->legal_form,
            'Partita IVA' => $client->vat_number,
            'Settore' => $client->sector,
            'ATECO' => trim(($client->ateco_effective_code ?: $client->ateco_code).' '.($client->ateco_effective_description ?: $client->ateco_description)),
            'Dimensione' => $client->company_size_computed ?: $client->company_size,
            'Sede legale' => trim($client->registered_office_city.' '.$client->registered_office_province),
            'Sedi' => $sites,
            'Attività svolta' => Str::limit((string) $client->activity_summary, 1500),
            'Oggetto sociale' => Str::limit((string) $client->business_purpose, 1500),
            'Bilanci' => $financials,
        ]);
    }

    private function application(GrantApplication $application): string
    {
        $items = $application->currentPlanVersion->items ?? collect();
        $plan = $items->map(fn (InvestmentPlanItem $item): string => sprintf(
            "\n  - %s: %s, %s", $item->category?->label() ?: 'Voce', $item->description, $this->euro((float) $item->planned_amount),
        ))->implode('');

        return $this->lines('PRATICA', [
            'Codice' => $application->code,
            'CUP' => $application->cup,
            'Investimento previsto' => $this->euro($application->planned_investment_amount),
            'Investimento ammesso' => $this->euro($application->admitted_investment_amount),
            'Contributo richiesto' => $this->euro($application->requested_aid_amount),
            'Contributo concesso' => $this->euro($application->granted_aid_amount),
            'Domanda presentata il' => $this->date($application->submitted_at),
            'Concessione del' => $this->date($application->granted_at),
            'Inizio investimento' => $this->date($application->investment_start_date),
            'Fine investimento' => $this->date($application->investment_end_date),
            'Piano delle spese' => $plan === '' ? null : $plan."\n  Totale: ".$this->euro((float) $items->sum('planned_amount')),
        ]);
    }

    private function project(Project $project): string
    {
        $actions = $project->actionPlans()->limit(self::MAX_ACTIONS)->get()->map(fn (ActionPlan $action): string => "\n  - ".implode(', ', array_filter([
            $action->title,
            $action->expected_output ? 'risultato: '.Str::limit($action->expected_output, 200) : null,
            $action->due_date ? 'entro il '.$this->date($action->due_date) : null,
        ])))->implode('');

        return $this->lines('PROGETTO', [
            'Nome' => $project->name,
            'Descrizione' => Str::limit((string) $project->description, 3000),
            'Investimento totale' => $this->euro($project->total_investment_amount),
            'Inizio' => $this->date($project->start_date),
            'Fine prevista' => $this->date($project->expected_end_date),
            'Attività' => $actions,
        ]);
    }

    /** @param  array<string, string|null>  $rows */
    private function lines(string $title, array $rows): string
    {
        $rows = array_filter($rows, fn (?string $value): bool => trim((string) $value) !== '');

        return $title."\n".implode("\n", array_map(fn (string $label, string $value): string => "- {$label}: {$value}", array_keys($rows), $rows))."\n";
    }

    private function euro(mixed $value): ?string
    {
        return is_numeric($value) ? number_format((float) $value, 2, ',', '.').' €' : null;
    }

    private function date(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? $value->format('d/m/Y') : null;
    }
}
