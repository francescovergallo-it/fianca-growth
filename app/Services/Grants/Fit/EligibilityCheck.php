<?php

namespace App\Services\Grants\Fit;

use App\Enums\AidScheme;
use App\Enums\CompanySizeClass;
use App\Enums\FitOutcome;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientNeed;
use App\Models\User;
use App\Services\Grants\CompanyProfileService;
use Illuminate\Support\Collection;

/**
 * Quest'azienda può partecipare a questo bando?
 *
 * Non è il punteggio del matcher: qui ogni requisito obbligatorio ha un esito
 * e un motivo, e un dato che manca, all'azienda o al bando, porta a «Da
 * verificare», mai a «Compatibile».
 */
class EligibilityCheck
{
    /** @var array<int, array<string, array<string, mixed>>> */
    private array $deMinimis = [];

    public function __construct(
        private readonly CompanyTraits $traits,
        private readonly CompanyProfileService $profile,
        private readonly ActivityMatch $activity,
        private readonly OwnershipMatch $ownership,
        private readonly SizeDoubt $doubt,
    ) {}

    /**
     * Le aziende che questa persona vede, con quello che serve al confronto.
     *
     * @return Collection<int, Client>
     */
    public function clientsFor(User $user): Collection
    {
        return Client::query()
            ->visibleTo($user)
            ->with(['sites', 'atecoCodes', 'people', 'participations', 'needs' => fn ($query) => $query->where('status', ClientNeed::STATUS_OPEN)])
            ->orderBy('company_name')
            ->get();
    }

    /**
     * @return array{outcome: FitOutcome, required: array<int, array{key: string, label: string, outcome: string, text: string}>, preferred: array<int, array{text: string, met: bool}>, weight: float}
     */
    public function check(Client $client, GrantRequirements $grant): array
    {
        $required = [
            'territory' => ['Territorio', $this->territory($client, $grant)],
            'ateco' => ['Settore (ATECO)', $this->ateco($client, $grant)],
            'size' => ['Dimensione', $this->size($client, $grant)],
            'scheme' => ['Regime di aiuto', $this->scheme($client, $grant)],
        ];

        $ownership = $this->ownership->required($client, $grant->ownership, $grant->about, $grant->who);

        // Quasi nessun bando lo chiede: la riga c'è solo quando serve.
        if ($ownership !== null || in_array('ownership', $grant->unconfirmed, true)) {
            $required['ownership'] = ['Imprese giovanili e femminili', $ownership ?? [FitOutcome::ToVerify, '']];
        }

        // Vale anche se il dato scritto sul bando oggi escluderebbe l'azienda.
        foreach ($grant->unconfirmed as $key) {
            $required[$key][1] = [FitOutcome::ToVerify, 'Nei documenti del bando c\'è un valore letto dal PDF, da confermare.'];
        }

        $needs = $client->needs->filter(fn (ClientNeed $need): bool => in_array($need->category->value, $grant->needs, true));

        $shared = $this->activity->shared($client, $grant->about);
        $activity = $shared === [] ? [] : [['text' => 'L\'attività dell\'azienda e il bando parlano di: '.implode(', ', $shared).'.', 'met' => true]];

        $rewards = $this->ownership->rewarded($client, $grant->ownership, $grant->about, $grant->who);
        $hints = ($shared === [] ? 0.0 : 0.5) + (array_filter(array_column($rewards, 'met')) === [] ? 0.0 : 0.5);

        return [
            'outcome' => FitOutcome::worst(array_map(fn (array $row): FitOutcome => $row[1][0], array_values($required))),
            'required' => array_map(fn (string $key, array $row): array => [
                'key' => $key, 'label' => $row[0], 'outcome' => $row[1][0]->value, 'text' => $row[1][1],
            ], array_keys($required), array_values($required)),
            'preferred' => [...$activity, ...$rewards, ...($needs->isEmpty()
                ? [['text' => 'Nessun bisogno registrato su questi temi.', 'met' => false]]
                : $needs->map(fn (ClientNeed $need): array => ['text' => "Copre il bisogno «{$need->title}».", 'met' => true])->values()->all())],
            // Un indizio pesa meno di qualunque bisogno dichiarato.
            'weight' => (float) $needs->sum(fn (ClientNeed $need): float => $need->weight()) + $hints,
        ];
    }

    /**
     * Quante aziende, per esito.
     *
     * @param  Collection<int, Client>  $clients
     * @return array{total: int, possible: int, compatible: int, to_verify: int, incompatible: int}
     */
    public function count(Collection $clients, GrantRequirements $grant): array
    {
        $by = $clients->countBy(fn (Client $client): string => $this->check($client, $grant)['outcome']->value);
        $of = fn (FitOutcome $outcome): int => (int) $by->get($outcome->value, 0);

        return [
            'total' => $clients->count(),
            'possible' => $of(FitOutcome::Compatible) + $of(FitOutcome::ToVerify),
            'compatible' => $of(FitOutcome::Compatible),
            'to_verify' => $of(FitOutcome::ToVerify),
            'incompatible' => $of(FitOutcome::Incompatible),
        ];
    }

    /** @return array{0: FitOutcome, 1: string} */
    private function territory(Client $client, GrantRequirements $grant): array
    {
        if ($grant->isNational()) {
            return [FitOutcome::Compatible, 'Il bando vale in tutta Italia.'];
        }

        if ($grant->territoryLevel === 'europeo') {
            return [FitOutcome::ToVerify, 'Il bando è europeo: controlla quali Paesi e quali partner ammette.'];
        }

        if ($grant->territory === null) {
            return [FitOutcome::ToVerify, 'Il territorio del bando non è ancora indicato.'];
        }

        if (! $this->traits->hasPlaces($client)) {
            return [FitOutcome::ToVerify, 'Manca la sede dell\'azienda.'];
        }

        $place = $this->traits->placeIn($client, $grant->territory);

        return match (true) {
            // Molti bandi ammettono chi apre una sede sul posto: non esclude.
            $place === null => [FitOutcome::ToVerify, "Nessuna sede risulta in: {$grant->territory}."],
            $place === 'region' && $grant->isPartialArea() => [FitOutcome::ToVerify, "Controlla che la sede rientri in: {$grant->territory}."],
            default => [FitOutcome::Compatible, "Ha una sede in: {$grant->territory}."],
        };
    }

    /** @return array{0: FitOutcome, 1: string} */
    private function ateco(Client $client, GrantRequirements $grant): array
    {
        // Anche senza limiti nel bando: certi settori sono esclusi per norma.
        if ($this->traits->atecoCodes($client) === []) {
            return [FitOutcome::ToVerify, 'Manca il codice ATECO dell\'azienda.'];
        }

        $excluded = $this->traits->excludedAteco($client, $grant->atecoExcluded);

        if ($excluded === null) {
            return $this->admittedAteco($client, $grant);
        }

        if (! $excluded['partial']) {
            return [FitOutcome::Incompatible, "Il codice {$excluded['code']} è fra quelli esclusi."];
        }

        $admitted = $this->admittedAteco($client, $grant);

        return $admitted[0] === FitOutcome::Compatible
            ? [FitOutcome::ToVerify, "Il codice secondario {$excluded['code']} è fra quelli esclusi: controlla che l'investimento riguardi un'altra attività."]
            : $admitted;
    }

    /** @return array{0: FitOutcome, 1: string} */
    private function admittedAteco(Client $client, GrantRequirements $grant): array
    {

        if (($code = $this->traits->vagueAteco($client, $grant->atecoExcluded)) !== null) {
            return [FitOutcome::ToVerify, "Il codice {$code} è troppo generico: una parte è esclusa."];
        }

        if ($grant->atecoIncluded === null) {
            return [FitOutcome::ToVerify, 'I settori ammessi dal bando non sono ancora indicati.'];
        }

        if ($grant->atecoIncluded === []) {
            return [FitOutcome::Compatible, 'Il bando non limita i settori.'];
        }

        if (($code = $this->traits->matchingAteco($client, $grant->atecoIncluded)) !== null) {
            return [FitOutcome::Compatible, $this->traits->isSecondary($client, $code)
                ? "Il codice secondario {$code} è fra quelli ammessi: controlla se il bando chiede che l'attività sia la prevalente."
                : "Il codice {$code} è fra quelli ammessi."];
        }

        if (($code = $this->traits->vagueAteco($client, $grant->atecoIncluded)) !== null) {
            return [FitOutcome::ToVerify, "Il codice {$code} è troppo generico: solo una parte è ammessa."];
        }

        if (($match = $this->traits->linkedAteco($client, $grant->atecoIncluded)) !== null) {
            return [FitOutcome::ToVerify, "Il codice {$match['own']} corrisponde a {$match['linked']} nell'altra classificazione ATECO (2022 e 2025), che è fra quelli ammessi: controlla il codice aggiornato in visura."];
        }

        return [FitOutcome::Incompatible, 'Nessun codice dell\'azienda è fra quelli ammessi.'];
    }

    /** @return array{0: FitOutcome, 1: string} */
    private function size(Client $client, GrantRequirements $grant): array
    {
        if ($grant->sizes === []) {
            return [FitOutcome::Compatible, 'Il bando ammette imprese di ogni dimensione.'];
        }

        if ($grant->sizes === null) {
            return [FitOutcome::ToVerify, 'Le dimensioni ammesse dal bando non sono ancora indicate.'];
        }

        // Con una dimensione dubbia né l'ammissione né l'esclusione reggono.
        if (($doubt = $this->doubt->for($client)) !== null) {
            return [FitOutcome::ToVerify, $doubt['text']];
        }

        $size = $this->traits->size($client);

        return match (true) {
            $size === null => [FitOutcome::ToVerify, 'Manca la dimensione dell\'azienda.'],
            in_array($size->value, $grant->sizes, true) => [FitOutcome::Compatible, $size->label().', ammessa.'],
            default => [FitOutcome::Incompatible, sprintf('%s, ma il bando ammette %s.', $size->label(), implode(', ', array_map(
                fn (string $value): string => mb_strtolower(CompanySizeClass::tryFrom($value)?->label() ?? $value),
                $grant->sizes
            )))],
        };
    }

    /** @return array{0: FitOutcome, 1: string} */
    private function scheme(Client $client, GrantRequirements $grant): array
    {
        if ($grant->scheme === null) {
            return [FitOutcome::ToVerify, 'Il regime di aiuto del bando non è ancora indicato.'];
        }

        if ($grant->scheme !== AidScheme::DeMinimis) {
            return [FitOutcome::Compatible, 'Non usa il plafond de minimis.'];
        }

        $this->deMinimis[$client->id] ??= $this->profile->deMinimisStatus($client);
        $status = $this->deMinimis[$client->id][$grant->deMinimisSector] ?? null;

        if ($status === null) {
            return [FitOutcome::ToVerify, 'Il plafond de minimis di questo settore non è calcolabile.'];
        }

        $left = number_format((float) $status['remaining'], 0, ',', '.').' €';

        return match (true) {
            $status['remaining'] <= 0.0 => [FitOutcome::Incompatible, 'Plafond de minimis esaurito.'],
            $grant->minAid !== null && $status['remaining'] < $grant->minAid => [FitOutcome::Incompatible, "Plafond de minimis residuo {$left}: meno del contributo minimo."],
            // Nessun aiuto scritto può voler dire «zero» o «nessuno ha guardato».
            $status['aid_count'] === 0 && ! $this->hasAidRegister($client) => [FitOutcome::ToVerify, 'Nessun aiuto registrato e manca la visura de minimis: il plafond va controllato.'],
            default => [FitOutcome::Compatible, "Plafond de minimis residuo: {$left}."],
        };
    }

    private function hasAidRegister(Client $client): bool
    {
        return ClientDocument::query()
            ->where('client_id', $client->id)
            ->where('is_current', true)
            ->whereHas('documentType', fn ($query) => $query->where('code', 'visura_de_minimis_rna'))
            ->exists();
    }
}
