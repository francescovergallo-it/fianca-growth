<?php

namespace App\Services\Grants;

use App\Enums\AidScheme;
use App\Enums\CompanySizeClass;
use App\Models\Client;
use App\Models\ClientFinancial;
use App\Models\ClientStateAid;
use App\Models\GrantApplication;
use App\Models\User;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Scheda azienda: dimensione d'impresa e plafond de minimis.
 *
 * Due calcoli che **non sono decisioni**.
 *
 * La **dimensione d'impresa** si calcola dai bilanci, ma imprese associate e
 * collegate vanno valutate da una persona: il calcolo non conosce la
 * compagine societaria. Per questo il risultato resta `company_size_computed`
 * e non sovrascrive il valore dichiarato in anagrafica, e resta marcato come
 * non verificato finché un operatore non lo conferma.
 *
 * Il **plafond de minimis** si calcola sul registro degli aiuti, ma il
 * registro è completo solo se qualcuno lo ha riempito. Il risultato è un
 * avviso con il residuo, non un blocco.
 *
 * Nessuna soglia è scritta qui: stanno in `config/finanza.php`, perché sono
 * dati normativi.
 */
class CompanyProfileService
{
    /**
     * Calcola la classe dimensionale dai dati di bilancio.
     *
     * Restituisce null quando i dati non bastano: una classe indovinata
     * cambierebbe l'intensità di aiuto, e l'errore emergerebbe solo dal
     * provvedimento.
     *
     * @return array{class: CompanySizeClass, year: int, reason: string}|null
     */
    public function computeCompanySize(Client $client): ?array
    {
        /** @var ClientFinancial|null $financial */
        $financial = ClientFinancial::query()
            ->where('client_id', $client->id)
            ->orderByDesc('year')
            ->get()
            ->first(fn (ClientFinancial $row): bool => $row->isUsableForSizing());

        if ($financial === null) {
            return null;
        }

        /** @var array<string, array<string, float|int>> $thresholds */
        $thresholds = (array) config('finanza.company_size.thresholds', []);

        $ula = (float) $financial->employees_ula;
        $revenue = $financial->revenue;
        $balance = $financial->balance_sheet_total;

        // Dalla classe più piccola alla più grande: la prima che rientra
        // vince. L'ordine conta, e viene dall'ordine delle chiavi in config.
        foreach ($thresholds as $key => $limits) {
            $class = CompanySizeClass::tryFrom($key);

            if ($class === null) {
                continue;
            }

            $maxUla = (float) ($limits['max_employees_ula'] ?? 0);

            if ($ula >= $maxUla) {
                continue;
            }

            // Il criterio è: ULA sotto il limite E almeno uno fra fatturato e
            // attivo sotto il proprio limite. L'«almeno uno» è il punto: una
            // azienda con molto attivo e poco fatturato resta piccola.
            $maxRevenue = (float) ($limits['max_revenue'] ?? 0);
            $maxBalance = (float) ($limits['max_balance_sheet_total'] ?? 0);

            $revenueOk = $revenue !== null && $revenue <= $maxRevenue;
            $balanceOk = $balance !== null && $balance <= $maxBalance;

            if ($revenueOk || $balanceOk) {
                return [
                    'class' => $class,
                    'year' => (int) $financial->year,
                    'reason' => sprintf(
                        'Esercizio %d: %s ULA, %s di fatturato, %s di attivo.',
                        $financial->year,
                        rtrim(rtrim(number_format($ula, 2, ',', '.'), '0'), ','),
                        $revenue === null ? 'dato assente' : number_format($revenue, 0, ',', '.').' EUR',
                        $balance === null ? 'dato assente' : number_format($balance, 0, ',', '.').' EUR'
                    ),
                ];
            }
        }

        // Nessuna classe PMI applicabile: grande impresa.
        return [
            'class' => CompanySizeClass::Grande,
            'year' => (int) $financial->year,
            'reason' => sprintf(
                'Esercizio %d: i parametri superano le soglie delle PMI.',
                $financial->year
            ),
        ];
    }

    /**
     * Scrive la classe calcolata sul cliente.
     *
     * NON tocca `company_size` dichiarato e NON marca la verifica: quella è
     * un atto separato di una persona, perché imprese associate e collegate
     * il calcolo non le vede.
     */
    public function refreshCompanySize(Client $client): ?CompanySizeClass
    {
        $computed = $this->computeCompanySize($client);

        $client->forceFill([
            'company_size_computed' => $computed['class']->value ?? null,
            'company_size_computed_year' => $computed['year'] ?? null,
            // Un ricalcolo rimette in discussione la verifica precedente: i
            // dati su cui era stata fatta sono cambiati.
            'company_size_verified_by_operator' => false,
            'company_size_verified_by' => null,
            'company_size_verified_at' => null,
        ])->save();

        return $computed['class'] ?? null;
    }

    /**
     * Un operatore dichiara di aver verificato la dimensione, imprese
     * associate e collegate incluse.
     */
    public function confirmCompanySize(Client $client, User $actor, ?string $note = null): Client
    {
        if ($client->company_size_computed === null) {
            throw new RuntimeException(
                'Non c\'è una dimensione calcolata da confermare: inserisci prima i dati di bilancio.'
            );
        }

        $client->forceFill([
            'company_size_verified_by_operator' => true,
            'company_size_verified_by' => $actor->id,
            'company_size_verified_at' => Carbon::now(),
            'company_size_note' => $note,
        ])->save();

        return $client->refresh();
    }

    /**
     * Plafond de minimis per settore.
     *
     * @return array<string, array<string, mixed>>
     */
    public function deMinimisStatus(Client $client, ?Carbon $reference = null): array
    {
        $reference ??= Carbon::today();

        $months = (int) config('finanza.de_minimis.period_months', 36);
        /** @var array<string, float> $ceilings */
        $ceilings = (array) config('finanza.de_minimis.ceilings', []);
        $warnPercent = (float) config('finanza.de_minimis.warning_threshold_percent', 80);

        $aids = ClientStateAid::query()
            ->where('client_id', $client->id)
            ->deMinimis()
            ->inRollingPeriod($months, $reference)
            ->get();

        $status = [];

        foreach ($ceilings as $sector => $ceiling) {
            $used = (float) $aids
                ->where('de_minimis_sector', $sector)
                ->sum('amount');

            $ceiling = (float) $ceiling;
            $remaining = max(0.0, $ceiling - $used);
            $percent = $ceiling > 0 ? ($used / $ceiling) * 100 : 0.0;

            $status[$sector] = [
                'sector' => $sector,
                'sector_label' => ClientStateAid::sectorOptions()[$sector] ?? $sector,
                'ceiling' => $ceiling,
                'used' => round($used, 2),
                'remaining' => round($remaining, 2),
                'used_percent' => round($percent, 1),
                'period_months' => $months,
                'period_from' => $reference->copy()->subMonths($months)->toDateString(),
                'exceeded' => $used > $ceiling,
                'near_ceiling' => $percent >= $warnPercent && $used <= $ceiling,
                'aid_count' => $aids->where('de_minimis_sector', $sector)->count(),

                // I massimali sono un dato normativo non verificato: va detto
                // a chi legge il numero.
                'validation_state' => (string) config('finanza.de_minimis.validation_state', 'da_validare'),
            ];
        }

        return $status;
    }

    /**
     * Verifica se una nuova agevolazione in de minimis sta nel plafond.
     *
     * Restituisce un avviso, non un divieto: la valutazione finale è
     * dell'operatore, perché il registro è completo solo se qualcuno lo ha
     * riempito, e un blocco su un registro incompleto fermerebbe una pratica
     * legittima.
     *
     * @return array<string, mixed>
     */
    public function checkDeMinimisHeadroom(
        Client $client,
        float $newAmount,
        string $sector = 'general',
        ?Carbon $reference = null,
    ): array {
        $status = $this->deMinimisStatus($client, $reference);
        $sectorStatus = $status[$sector] ?? null;

        if ($sectorStatus === null) {
            return [
                'checked' => false,
                'message' => sprintf('Settore de minimis «%s» non configurato.', $sector),
            ];
        }

        $projected = $sectorStatus['used'] + $newAmount;
        $exceeds = $projected > $sectorStatus['ceiling'];

        return [
            'checked' => true,
            'sector' => $sector,
            'sector_label' => $sectorStatus['sector_label'],
            'ceiling' => $sectorStatus['ceiling'],
            'already_used' => $sectorStatus['used'],
            'new_amount' => round($newAmount, 2),
            'projected' => round($projected, 2),
            'exceeds' => $exceeds,
            'overflow' => $exceeds ? round($projected - $sectorStatus['ceiling'], 2) : 0.0,
            'remaining_after' => $exceeds ? 0.0 : round($sectorStatus['ceiling'] - $projected, 2),
            'message' => $exceeds
                ? sprintf(
                    'Con questa agevolazione il plafond de minimis (%s EUR su %d mesi) verrebbe superato '
                    .'di circa %s EUR. Verifica il registro degli aiuti prima di procedere.',
                    number_format($sectorStatus['ceiling'], 0, ',', '.'),
                    $sectorStatus['period_months'],
                    number_format($projected - $sectorStatus['ceiling'], 0, ',', '.')
                )
                : sprintf(
                    'Dopo questa agevolazione resterebbero circa %s EUR di plafond de minimis.',
                    number_format($sectorStatus['ceiling'] - $projected, 0, ',', '.')
                ),
            'validation_state' => $sectorStatus['validation_state'],
        ];
    }

    /**
     * Cumulo sugli stessi costi di una pratica.
     *
     * Somma gli altri aiuti dichiarati e confronta con l'intensità massima.
     * Il sistema avvisa; la valutazione resta all'operatore, perché il cumulo
     * non è calcolabile senza leggere i due provvedimenti.
     *
     * @return array<string, mixed>
     */
    public function cumulationStatus(GrantApplication $application): array
    {
        $application->loadMissing('cumulations');

        $otherAids = (float) $application->cumulations->sum('amount');
        $ourAid = (float) ($application->granted_aid_amount ?? $application->requested_aid_amount ?? 0);
        $investment = $application->referenceInvestmentAmount();

        $totalAid = $otherAids + $ourAid;

        // L'intensità complessiva si misura sull'investimento: senza
        // l'investimento non c'è un denominatore e il calcolo non si fa.
        $intensity = $investment !== null && $investment > 0
            ? ($totalAid / $investment) * 100
            : null;

        return [
            'has_cumulations' => $application->cumulations->isNotEmpty(),
            'other_aids_total' => round($otherAids, 2),
            'our_aid' => round($ourAid, 2),
            'total_aid' => round($totalAid, 2),
            'investment' => $investment,
            'combined_intensity_percent' => $intensity === null ? null : round($intensity, 1),
            'items' => $application->cumulations->map(fn ($cumulation): array => [
                'id' => $cumulation->id,
                'description' => $cumulation->description,
                'authority' => $cumulation->authority,
                'aid_scheme_label' => $cumulation->aid_scheme->label(),
                'amount' => $cumulation->amount,
                'overlapping_costs_note' => $cumulation->overlapping_costs_note,
            ])->values()->all(),
            'notice' => $application->cumulations->isEmpty()
                ? null
                : 'La somma degli aiuti sugli stessi costi è un avviso, non una decisione: '
                    .'l\'intensità massima cumulabile va verificata sui provvedimenti.',
        ];
    }

    /**
     * Registra un aiuto nel registro.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordStateAid(Client $client, array $data, User $actor): ClientStateAid
    {
        return ClientStateAid::query()->create([
            'tenant_id' => $client->tenant_id ?? 'default',
            'client_id' => $client->id,
            'grant_application_id' => $data['grant_application_id'] ?? null,
            'authority' => $data['authority'],
            'measure_name' => $data['measure_name'],
            'aid_scheme' => $data['aid_scheme'] ?? AidScheme::DeMinimis->value,
            'de_minimis_sector' => $data['de_minimis_sector'] ?? 'general',
            'granted_at' => $data['granted_at'],
            'amount' => (float) $data['amount'],
            'source' => $data['source'] ?? ClientStateAid::SOURCE_MANUAL,
            'rna_reference' => $data['rna_reference'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);
    }

    /**
     * Registra o aggiorna i dati economici di un anno.
     *
     * @param  array<string, mixed>  $data
     */
    public function upsertFinancial(Client $client, int $year, array $data, User $actor): ClientFinancial
    {
        /** @var ClientFinancial $financial */
        $financial = ClientFinancial::query()->updateOrCreate(
            ['client_id' => $client->id, 'year' => $year],
            [
                'tenant_id' => $client->tenant_id ?? 'default',
                'revenue' => $data['revenue'] ?? null,
                'balance_sheet_total' => $data['balance_sheet_total'] ?? null,
                'employees_ula' => $data['employees_ula'] ?? null,
                'net_profit' => $data['net_profit'] ?? null,
                'source' => $data['source'] ?? ClientFinancial::SOURCE_MANUAL,
                'extracted_from_document_id' => $data['extracted_from_document_id'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
            ]
        );

        // Un dato inserito a mano è già confermato per definizione: lo ha
        // scritto una persona guardando il bilancio.
        if ($financial->source === ClientFinancial::SOURCE_MANUAL) {
            $financial->forceFill([
                'confirmed_by' => $actor->id,
                'confirmed_at' => Carbon::now(),
            ])->save();
        }

        // La dimensione si ricalcola subito: lasciarla al prossimo passaggio
        // significherebbe mostrare una classe basata su dati vecchi.
        $this->refreshCompanySize($client);

        return $financial->refresh();
    }

    /**
     * Conferma un dato estratto con AI.
     */
    public function confirmFinancial(ClientFinancial $financial, User $actor): ClientFinancial
    {
        $financial->forceFill([
            'confirmed_by' => $actor->id,
            'confirmed_at' => Carbon::now(),
        ])->save();

        $client = $financial->client;

        if ($client !== null) {
            $this->refreshCompanySize($client);
        }

        return $financial->refresh();
    }
}
