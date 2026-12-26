<?php

namespace App\Http\Controllers;

use App\Enums\ClientNotice;
use App\Enums\FitOutcome;
use App\Models\Client;
use App\Models\GrantProgram;
use App\Models\RadarItem;
use App\Services\Grants\Fit\EligibilityCheck;
use App\Services\Grants\Fit\GrantComparison;
use App\Services\Grants\Fit\GrantNoticeService;
use App\Services\Grants\Fit\GrantRequirements;
use App\Services\Grants\Fit\SizeDoubt;
use App\Support\ItalianNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Quali aziende per questo bando, quali bandi per questa azienda.
 */
class GrantFitController extends Controller
{
    public function __construct(
        private readonly EligibilityCheck $eligibility,
        private readonly GrantNoticeService $notices,
        private readonly SizeDoubt $doubt,
    ) {}

    public function program(Request $request, GrantProgram $grantProgram): Response
    {
        Gate::authorize('view', $grantProgram);

        $clients = $this->eligibility->clientsFor($request->user());
        $requirements = GrantRequirements::fromProgram($grantProgram);
        $results = $this->results($clients, $requirements);
        $recipients = $this->notices->recipients($grantProgram, $clients, array_map(fn (array $r): FitOutcome => $r['outcome'], $results));

        return Inertia::render('Grants/Fit/Index', [
            'source' => [
                'kind' => 'program', 'id' => $grantProgram->id, 'name' => $grantProgram->name,
                'budget' => $grantProgram->total_budget, 'beneficiaries' => $grantProgram->beneficiaries,
                'validated' => $grantProgram->validation_state?->isValidated() ?? false,
                'other_requirements' => GrantRequirements::hasOther($grantProgram),
                'unconfirmed' => $requirements->unconfirmed !== [],
                'empty_to_confirm' => GrantRequirements::emptyToConfirm($grantProgram),
            ],
            'rows' => $this->rows($clients, $results, $recipients),
            'can_fix' => $request->user()->canWrite(),
            'notice' => $request->user()->canWrite() ? [
                'blocked' => $this->notices->blocked($grantProgram),
                'draft' => $this->notices->draft($grantProgram),
            ] : null,
        ]);
    }

    /**
     * L'anteprima dal radar: niente viene creato, e da qui non si avvisa nessuno.
     */
    public function radar(Request $request, RadarItem $radarItem): Response|RedirectResponse
    {
        Gate::authorize('view', $radarItem);

        if ($radarItem->cataloguedProgram !== null) {
            return redirect()->route('grant-programs.fit', $radarItem->cataloguedProgram);
        }

        $requirements = GrantRequirements::fromRadar($radarItem);
        $clients = $this->eligibility->clientsFor($request->user());

        return Inertia::render('Grants/Fit/Index', [
            'source' => [
                'kind' => 'radar', 'id' => $radarItem->id, 'name' => $radarItem->title,
                'budget_text' => $radarItem->sheet['dotazione_finanziaria'] ?? null,
                'beneficiaries' => $radarItem->sheet['beneficiari'] ?? null,
                'readable' => $requirements !== null,
                'other_requirements' => filled($radarItem->sheet['beneficiari'] ?? null),
            ],
            'rows' => $requirements === null ? [] : $this->rows($clients, $this->results($clients, $requirements), []),
            'can_fix' => $request->user()->canWrite(),
            'notice' => null,
        ]);
    }

    /**
     * L'invio, dopo la conferma. Chi si può avvisare si ricontrolla adesso:
     * nel frattempo qualcuno può essersi disiscritto.
     */
    public function notify(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('view', $grantProgram);

        $data = $request->validate([
            'client_ids' => ['required', 'array', 'min:1', 'max:500'],
            'client_ids.*' => ['integer', 'distinct'],
            'message' => ['required', 'string', 'max:5000'],
            'notice' => ['required', ClientNotice::rule()],
            'confirmed' => ['accepted'],
        ], [
            'client_ids.required' => 'Scegli almeno un\'azienda.',
            'message.required' => 'Scrivi il messaggio per le aziende.',
            'confirmed.accepted' => 'Conferma di aver riletto il messaggio e i destinatari.',
        ]);

        if (($blocked = $this->notices->blocked($grantProgram)) !== null) {
            return back()->with('error', $blocked);
        }

        if ($this->notices->promises($data['message'])) {
            throw ValidationException::withMessages(['message' => 'Il messaggio sembra promettere il contributo: lo decide l\'ente. Riscrivi la frase.']);
        }

        $clients = $this->eligibility->clientsFor($request->user())->whereIn('id', $data['client_ids'])->values();
        $results = $this->results($clients, GrantRequirements::fromProgram($grantProgram));
        $recipients = $this->notices->recipients($grantProgram, $clients, array_map(fn (array $r): FitOutcome => $r['outcome'], $results));

        $sent = 0;
        $skipped = [];

        foreach ($clients as $client) {
            $state = $recipients[$client->id];

            $done = $state['selectable'] && $this->notices->send(
                $grantProgram, $client, $request->user(), $data['message'], ClientNotice::wantsEmail($data['notice']),
                array_map(fn (array $row): array => ['kind' => $row['key'], 'text' => $row['text']], $results[$client->id]['required']),
            );

            $done ? $sent++ : $skipped[] = $client->company_name.': '.($state['reason'] ?? 'già avvisata.');
        }

        return back()
            ->with('success', match ($sent) {
                0 => null,
                1 => 'Avviso inviato a un\'azienda.',
                default => "Avviso inviato a {$sent} aziende.",
            })
            ->with('error', $skipped === [] ? ($sent === 0 ? 'Nessun avviso inviato.' : null) : 'Non avvisate: '.implode(' · ', $skipped));
    }

    /** Il contributo medio atteso: vuoto torna alla media fra minimo e massimo. */
    public function expectedAid(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('update', $grantProgram);

        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), ['expected_aid_amount']));

        $data = $request->validate(
            ['expected_aid_amount' => ['nullable', 'numeric', 'min:1', 'max:99999999999']],
            [],
            ['expected_aid_amount' => 'contributo medio']
        );

        // Una stima dello studio: non è un dato del bando e non riapre la validazione.
        $grantProgram->update(['expected_aid_amount' => $data['expected_aid_amount'] ?? null]);

        return back()->with('success', 'Contributo medio aggiornato.');
    }

    public function compare(Request $request, GrantComparison $comparison): Response
    {
        Gate::authorize('viewAny', GrantProgram::class);

        $data = $request->validate([
            'bandi' => ['nullable', 'array', 'max:4'],
            'bandi.*' => ['integer'],
            'azienda' => ['nullable', 'integer'],
        ]);

        $programs = GrantProgram::query()->with(['expenseCategories', 'aidIntensities.expenseCategory'])->whereKey($data['bandi'] ?? [])->orderBy('name')->get();
        $clients = Client::query()->visibleTo($request->user());
        // Un'azienda che non si vede non esiste.
        $client = isset($data['azienda']) ? (clone $clients)->with(['sites', 'atecoCodes', 'people', 'participations', 'needs'])->findOrFail($data['azienda']) : null;

        return Inertia::render('Grants/Fit/Compare', [
            'programs' => GrantProgram::query()->orderBy('name')->get(['id', 'name', 'edition'])->map->only(['id', 'name', 'edition']),
            'clients' => $clients->orderBy('company_name')->get(['id', 'company_name'])->map->only(['id', 'company_name']),
            'size_doubt' => $client === null ? null : $this->doubt->for($client),
            'can_fix' => $request->user()->canWrite(),
            'selected' => ['programs' => $programs->modelKeys(), 'client' => $client?->id],
            'comparison' => $programs->count() < 2 ? null : $comparison->build($programs, $client),
        ]);
    }

    /**
     * @param  Collection<int, Client>  $clients
     * @return array<int, array<string, mixed>>
     */
    private function results(Collection $clients, GrantRequirements $requirements): array
    {
        return $clients->mapWithKeys(fn (Client $client): array => [$client->id => $this->eligibility->check($client, $requirements)])->all();
    }

    /**
     * Prima i compatibili, e a parità chi ha un bisogno da coprire.
     *
     * @param  Collection<int, Client>  $clients
     * @param  array<int, array<string, mixed>>  $results
     * @param  array<int, array<string, mixed>>  $recipients
     * @return array<int, array<string, mixed>>
     */
    private function rows(Collection $clients, array $results, array $recipients): array
    {
        $order = array_flip(array_column(FitOutcome::cases(), 'value'));

        return $clients->map(fn (Client $client): array => [
            'id' => $client->id,
            'company_name' => $client->company_name,
            'outcome' => $results[$client->id]['outcome']->value,
            'outcome_label' => $results[$client->id]['outcome']->label(),
            'required' => $results[$client->id]['required'],
            'preferred' => $results[$client->id]['preferred'],
            'weight' => $results[$client->id]['weight'],
            'size_doubt' => $this->doubt->for($client),
            'recipient' => $recipients[$client->id] ?? null,
        ])->sortBy([
            fn (array $a, array $b): int => $order[$a['outcome']] <=> $order[$b['outcome']],
            fn (array $a, array $b): int => $b['weight'] <=> $a['weight'],
            fn (array $a, array $b): int => strcasecmp($a['company_name'], $b['company_name']),
        ])->values()->all();
    }
}
