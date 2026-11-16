<?php

namespace App\Services\Grants;

use App\Enums\CompanySizeClass;
use App\Enums\OpportunityStatus;
use App\Models\Client;
use App\Models\ClientNeed;
use App\Models\GrantOpportunity;
use App\Models\GrantProgram;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Incrocia bisogni, profilo azienda e bandi aperti.
 *
 * Il risultato è una **proposta**, non una decisione: ogni opportunità nasce in
 * stato `proposta_sistema` e non raggiunge il cliente finché una persona non
 * l'ha approvata e non ha scritto il messaggio. Un bando proposto male costa
 * credibilità allo studio, e questo matcher lavora su corrispondenze di
 * categoria, non su una lettura del bando.
 *
 * Ciò che il matcher **esclude** conta più di ciò che propone: un bando chiuso,
 * fuori dimensione d'impresa o con ATECO escluso non è un'opportunità a
 * punteggio basso, è un bando a cui l'azienda non può partecipare. Proporlo
 * comunque farebbe perdere tempo a chi lo valuta.
 *
 * Il territorio, invece, NON esclude: è testo libero («Puglia», «ZES Jonica»,
 * «aree interne») e una corrispondenza affidabile richiederebbe una tabella
 * geografica che la piattaforma non ha. Quando corrisponde è un bonus; quando
 * no, il bando resta in elenco.
 */
class OpportunityMatcher
{
    /**
     * Punteggio minimo per generare una proposta.
     *
     * Sotto questa soglia la corrispondenza è troppo debole: una proposta
     * debole in mezzo a quelle buone le fa sembrare tutte approssimative.
     */
    private const MIN_SCORE = 2.0;

    /**
     * Calcola le opportunità per un'azienda.
     *
     * Idempotente: aggiorna punteggio e motivazioni delle proposte esistenti
     * senza toccare quelle che lo staff ha già valutato.
     *
     * @return array{created: int, updated: int, skipped: int}
     */
    public function matchForClient(Client $client): array
    {
        $needs = ClientNeed::query()
            ->where('client_id', $client->id)
            ->open()
            ->get();

        $programs = GrantProgram::query()
            ->openOrUpcoming()
            ->with(['expenseCategories', 'rules'])
            ->get();

        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($programs as $program) {
            $evaluation = $this->evaluate($client, $program, $needs);

            if ($evaluation === null) {
                $skipped++;

                continue;
            }

            $existing = GrantOpportunity::query()
                ->where('client_id', $client->id)
                ->where('grant_program_id', $program->id)
                ->first();

            if ($existing !== null) {
                // Una proposta già valutata dallo staff non si tocca: il
                // matcher non deve riportare in discussione una decisione
                // umana, né cambiare il messaggio scritto per il cliente.
                if ($existing->status !== OpportunityStatus::PropostaSistema) {
                    $skipped++;

                    continue;
                }

                $existing->update([
                    'score' => $evaluation['score'],
                    'reasons' => $evaluation['reasons'],
                ]);

                $this->syncNeeds($existing, $evaluation['needs']);
                $updated++;

                continue;
            }

            $opportunity = GrantOpportunity::query()->create([
                'tenant_id' => $client->tenant_id ?? 'default',
                'client_id' => $client->id,
                'grant_program_id' => $program->id,
                'score' => $evaluation['score'],
                'reasons' => $evaluation['reasons'],
                'status' => OpportunityStatus::PropostaSistema,
            ]);

            $this->syncNeeds($opportunity, $evaluation['needs']);
            $created++;
        }

        return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
    }

    /**
     * Ricalcolo su tutti i clienti.
     *
     * @return array{created: int, updated: int, skipped: int}
     */
    public function matchAll(): array
    {
        $totals = ['created' => 0, 'updated' => 0, 'skipped' => 0];

        foreach (Client::query()->cursor() as $client) {
            $result = $this->matchForClient($client);

            foreach ($totals as $key => $value) {
                $totals[$key] = $value + $result[$key];
            }
        }

        return $totals;
    }

    /**
     * Valuta un bando per un'azienda.
     *
     * Restituisce null quando il bando va ESCLUSO: è diverso da un punteggio
     * zero, e tenerli distinti evita di presentare come «debole» un bando a
     * cui l'azienda non può partecipare.
     *
     * @param  Collection<int, ClientNeed>  $needs
     * @return array{score: float, reasons: array<int, array<string, mixed>>, needs: array<int, int>}|null
     */
    public function evaluate(Client $client, GrantProgram $program, Collection $needs): ?array
    {
        // --- Esclusioni ---
        $exclusion = $this->exclusionReason($client, $program);

        if ($exclusion !== null) {
            return null;
        }

        $score = 0.0;
        $reasons = [];
        $matchedNeedIds = [];

        // --- Bisogni coperti ---
        $programCategories = array_map(
            fn ($value): string => (string) $value,
            $program->need_categories ?? []
        );

        foreach ($needs as $need) {
            if (! in_array($need->category->value, $programCategories, true)) {
                continue;
            }

            $score += $need->weight();
            $matchedNeedIds[] = (int) $need->id;

            $reasons[] = [
                'kind' => 'need',
                'text' => sprintf(
                    'Copre il bisogno «%s» (%s, priorità %s).',
                    $need->title,
                    $need->category->label(),
                    $need->priority
                ),
            ];
        }

        // --- Territorio ---
        if ($this->territoryMatches($client, $program)) {
            $score += 1.0;
            $reasons[] = [
                'kind' => 'territory',
                'text' => sprintf('Territorio compatibile: %s.', (string) $program->territory),
            ];
        }

        // --- Dimensione d'impresa ---
        $size = $this->effectiveCompanySize($client);

        if ($size !== null && $this->sizeIsEligible($size, $program)) {
            $score += 1.0;
            $reasons[] = [
                'kind' => 'size',
                'text' => sprintf('Dimensione ammessa dal bando: %s.', $size->label()),
            ];
        }

        // --- ATECO ---
        if ($this->atecoIsIncluded($client, $program)) {
            $score += 1.5;
            $reasons[] = [
                'kind' => 'ateco',
                'text' => sprintf('Codice ATECO %s fra quelli ammessi.', (string) $client->ateco_code),
            ];
        }

        // --- Sportello ---
        if ($program->window_closes_at !== null) {
            $days = (int) now()->startOfDay()->diffInDays($program->window_closes_at, false);

            if ($days >= 0 && $days <= 30) {
                // Urgenza, non merito: alza la priorità di valutazione ma il
                // motivo è dichiarato, così chi legge non lo confonde con un
                // abbinamento migliore.
                $score += 0.5;
                $reasons[] = [
                    'kind' => 'deadline',
                    'text' => sprintf('Lo sportello chiude fra %d giorni.', $days),
                ];
            }
        }

        if ($score < self::MIN_SCORE) {
            return null;
        }

        return [
            'score' => round($score, 2),
            'reasons' => $reasons,
            'needs' => $matchedNeedIds,
        ];
    }

    /**
     * Motivo per cui un bando va escluso, o null se è ammissibile.
     *
     * Reso pubblico perché serve anche all'interfaccia: all'operatore che
     * cerca un bando a mano è utile sapere perché il matcher non l'ha
     * proposto.
     */
    public function exclusionReason(Client $client, GrantProgram $program): ?string
    {
        if (! $program->is_active) {
            return 'Il bando è disattivato in catalogo.';
        }

        /*
         * Il territorio NON esclude.
         *
         * `grant_programs.territory` è testo libero, e nei bandi reali vale
         * «Puglia», «ZES Jonica», «aree interne», «Comune di Taranto»: una
         * corrispondenza affidabile richiederebbe una tabella geografica che
         * la piattaforma non ha. Escludere su un confronto che non può
         * funzionare nasconderebbe ogni bando legittimo, che è il danno
         * peggiore fra i due.
         *
         * Quando il territorio corrisponde è un bonus al punteggio; quando
         * non corrisponde, il bando resta in elenco e l'operatore legge.
         */

        $size = $this->effectiveCompanySize($client);

        if (
            $size !== null
            && ($program->eligible_company_sizes ?? []) !== []
            && ! $this->sizeIsEligible($size, $program)
        ) {
            return sprintf('Dimensione d\'impresa non ammessa: l\'azienda è %s.', $size->label());
        }

        if ($this->atecoIsExcluded($client, $program)) {
            return sprintf('Codice ATECO %s fra quelli esclusi dal bando.', (string) $client->ateco_code);
        }

        // Un bando con ATECO ammessi dichiarati e un'azienda fuori elenco:
        // escluso. Senza ATECO sull'azienda non si esclude, perché il dato
        // manca e non si può concludere nulla.
        $included = $program->ateco_included ?? [];

        if (
            $included !== []
            && $client->ateco_code !== null
            && ! $this->atecoIsIncluded($client, $program)
        ) {
            return sprintf('Codice ATECO %s non fra quelli ammessi.', (string) $client->ateco_code);
        }

        return null;
    }

    /**
     * Dimensione d'impresa da usare per l'ammissibilità.
     *
     * Si preferisce quella CALCOLATA: il valore dichiarato in anagrafica
     * ammette anche «startup», che non è una dimensione.
     */
    private function effectiveCompanySize(Client $client): ?CompanySizeClass
    {
        $computed = CompanySizeClass::tryFrom((string) $client->company_size_computed);

        if ($computed !== null) {
            return $computed;
        }

        return CompanySizeClass::tryFrom((string) $client->company_size);
    }

    private function sizeIsEligible(CompanySizeClass $size, GrantProgram $program): bool
    {
        $eligible = $program->eligible_company_sizes ?? [];

        // Nessun limite dichiarato: ammesse tutte.
        return $eligible === [] || in_array($size->value, $eligible, true);
    }

    /**
     * Il territorio del bando corrisponde a quello dell'azienda.
     *
     * Il confronto passa dalla mappa provincia → regione in
     * `config/finanza.php`: un bando «per la Puglia» e un'azienda in
     * provincia di «TA» non si riconoscerebbero mai con un confronto
     * testuale, ed è esattamente il caso più comune.
     *
     * Si confrontano, in ordine: la regione dedotta dalla provincia, la
     * provincia stessa e il comune. Il comune serve ai bandi comunali, che
     * esistono.
     */
    private function territoryMatches(Client $client, GrantProgram $program): bool
    {
        $territory = mb_strtolower(trim((string) ($program->territory ?? '')));

        if ($territory === '') {
            // Bando nazionale o territorio non dichiarato: nessun bonus,
            // nessuna esclusione.
            return false;
        }

        foreach ($this->clientTerritories($client) as $candidate) {
            if ($candidate === '') {
                continue;
            }

            // Confronto bidirezionale: il bando può dire «Puglia» e l'azienda
            // essere in «Puglia», oppure il bando dire «Provincia di Taranto»
            // e l'azienda avere comune «Taranto».
            if (str_contains($territory, $candidate) || str_contains($candidate, $territory)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Territori dell'azienda, dal più ampio al più specifico.
     *
     * @return array<int, string>
     */
    private function clientTerritories(Client $client): array
    {
        /** @var array<string, string> $provinceToRegion */
        $provinceToRegion = (array) config('finanza.territory.province_to_region', []);

        $provinces = array_filter([
            $client->province,
            $client->registered_office_province,
        ]);

        $territories = [];

        foreach ($provinces as $province) {
            $code = strtoupper(trim((string) $province));

            if (isset($provinceToRegion[$code])) {
                $territories[] = mb_strtolower($provinceToRegion[$code]);
            }

            $territories[] = mb_strtolower($code);
        }

        foreach ([$client->city, $client->registered_office_city] as $city) {
            if (filled($city)) {
                $territories[] = mb_strtolower(trim((string) $city));
            }
        }

        return array_values(array_unique(array_filter($territories)));
    }

    /**
     * ATECO ammesso.
     *
     * Il confronto è per PREFISSO: i bandi elencano spesso divisioni («10»,
     * «25.6») e l'azienda ha il codice completo («10.71.20»). Un confronto
     * esatto non troverebbe mai niente.
     */
    private function atecoIsIncluded(Client $client, GrantProgram $program): bool
    {
        return $this->atecoMatches($client->ateco_code, $program->ateco_included ?? []);
    }

    private function atecoIsExcluded(Client $client, GrantProgram $program): bool
    {
        return $this->atecoMatches($client->ateco_code, $program->ateco_excluded ?? []);
    }

    /**
     * @param  array<int, string>  $codes
     */
    private function atecoMatches(?string $clientCode, array $codes): bool
    {
        if ($clientCode === null || $codes === []) {
            return false;
        }

        $normalized = preg_replace('/[^0-9.]/', '', $clientCode) ?? '';

        foreach ($codes as $code) {
            $candidate = preg_replace('/[^0-9.]/', '', (string) $code) ?? '';

            if ($candidate !== '' && str_starts_with($normalized, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, int>  $needIds
     */
    private function syncNeeds(GrantOpportunity $opportunity, array $needIds): void
    {
        DB::transaction(function () use ($opportunity, $needIds): void {
            $opportunity->needs()->sync($needIds);
        });
    }
}
