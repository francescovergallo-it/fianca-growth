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
            // Il giro notturno attraversa gli studi: il catalogo è quello
            // dello studio del cliente, non tutti.
            ->where('tenant_id', $client->tenant_id ?? 'default')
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
                'text' => sprintf(
                    'Codice ATECO %s fra quelli ammessi.',
                    $this->matchingAtecoCode($client, $program->ateco_included ?? [])
                        ?? (string) $client->ateco_code
                ),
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

        // Non toglie e non aggiunge punti: chi valuta deve saperlo.
        if ($program->needsDeadlineCheck()) {
            $reasons[] = [
                'kind' => 'deadline',
                'text' => 'Scadenza del bando da verificare prima di proporlo.',
            ];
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
            return sprintf(
                'Codice ATECO %s fra quelli esclusi dal bando.',
                $this->matchingAtecoCode($client, $program->ateco_excluded ?? [])
                    ?? (string) $client->ateco_code
            );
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
     * **Comprende le unità locali**, e non è un dettaglio: i bandi regionali
     * guardano dove si fa l'investimento, non dove è la sede legale. Un'azienda
     * con sede a Taranto e stabilimento in Basilicata, senza questo, non
     * vedrebbe nessun bando lucano — e nessuno si accorgerebbe del motivo,
     * perché il risultato è semplicemente una misura in meno nell'elenco.
     *
     * La regione dell'unità si legge dalla colonna quando c'è: dedurla dalla
     * provincia funziona, ma una regione dichiarata vale di più di una
     * dedotta, e le unità locali spesso stanno in province che nella mappa non
     * ci sono ancora.
     *
     * @return array<int, string>
     */
    private function clientTerritories(Client $client): array
    {
        /** @var array<string, string> $provinceToRegion */
        $provinceToRegion = (array) config('finanza.territory.province_to_region', []);

        $territories = [];

        $aggiungiProvincia = function (?string $province) use (&$territories, $provinceToRegion): void {
            $code = strtoupper(trim((string) $province));

            if ($code === '') {
                return;
            }

            if (isset($provinceToRegion[$code])) {
                $territories[] = mb_strtolower($provinceToRegion[$code]);
            }

            $territories[] = mb_strtolower($code);
        };

        $aggiungiTesto = function (?string $value) use (&$territories): void {
            if (filled($value)) {
                $territories[] = mb_strtolower(trim((string) $value));
            }
        };

        $aggiungiProvincia($client->province);
        $aggiungiProvincia($client->registered_office_province);
        $aggiungiTesto($client->city);
        $aggiungiTesto($client->registered_office_city);

        foreach ($client->sites as $site) {
            $aggiungiTesto($site->region);
            $aggiungiProvincia($site->province);
            $aggiungiTesto($site->city);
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
        return $this->anyAtecoMatches($client, $program->ateco_included ?? []);
    }

    /**
     * Esclusione: basta UN codice escluso.
     *
     * Asimmetrico rispetto all'inclusione, di proposito. Se una sola delle
     * attività dell'impresa è fra quelle escluse dal bando, il bando la
     * esclude: trattarlo come l'inclusione — «ne basta uno ammesso» —
     * proporrebbe una misura a cui l'azienda non può accedere, e il diniego
     * arriverebbe dopo settimane di lavoro.
     */
    private function atecoIsExcluded(Client $client, GrantProgram $program): bool
    {
        return $this->anyAtecoMatches($client, $program->ateco_excluded ?? []);
    }

    /**
     * Tutti i codici ATECO dell'impresa, confrontati con un elenco.
     *
     * Non solo quello della visura: le società non aggiornano il codice quando
     * l'attività cambia, e quello vero emerge dal colloquio o dalle fatture.
     * Con il solo codice della visura il match scartava misure adatte senza
     * che nessuno capisse perché.
     *
     * @param  array<int, string>  $codes
     */
    private function anyAtecoMatches(Client $client, array $codes): bool
    {
        if ($codes === []) {
            return false;
        }

        foreach ($this->clientAtecoCodes($client) as $clientCode) {
            if ($this->atecoMatches($clientCode, $codes)) {
                return true;
            }
        }

        return false;
    }

    /**
     * I codici ATECO dell'impresa: visura, effettivo, secondari, unità locali.
     *
     * @return array<int, string>
     */
    private function clientAtecoCodes(Client $client): array
    {
        $codes = [
            $client->ateco_code,
            $client->ateco_effective_code,
        ];

        foreach ($client->atecoCodes as $row) {
            $codes[] = $row->code;
        }

        foreach ($client->sites as $site) {
            $codes[] = $site->ateco_code;
        }

        return array_values(array_unique(array_filter(
            $codes,
            fn ($code): bool => filled($code)
        )));
    }

    /**
     * Quale dei codici dell'impresa ha fatto match.
     *
     * Serve al messaggio: «codice ATECO fra quelli ammessi» senza dire quale,
     * su un'azienda con tre codici, non si può verificare.
     *
     * @param  array<int, string>  $codes
     */
    private function matchingAtecoCode(Client $client, array $codes): ?string
    {
        foreach ($this->clientAtecoCodes($client) as $clientCode) {
            if ($this->atecoMatches($clientCode, $codes)) {
                return $clientCode;
            }
        }

        return null;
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
