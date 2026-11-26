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
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Scheda azienda: dimensione d'impresa e plafond de minimis.
 *
 * Due calcoli che **non sono decisioni**.
 *
 * La **dimensione d'impresa** si calcola dai bilanci e, dal 26/11/2026, sui
 * dati di gruppo quando ci sono: le soglie si applicano ai dati aggregati con
 * associate e collegate, non a quelli della singola impresa (Allegato I Reg.
 * UE 651/2014 art. 6). L'aggregazione vale però **solo se completa**: se di
 * una collegata manca il bilancio, la classe resta quella della singola
 * impresa e lo si dichiara — un totale più basso del vero classificherebbe
 * l'impresa troppo in basso, cioè l'errore di partenza travestito da calcolo.
 *
 * Il risultato resta `company_size_computed` e non sovrascrive il valore
 * dichiarato in anagrafica, e resta marcato come non verificato finché un
 * operatore non lo conferma: i rapporti tramite persone fisiche e le
 * operazioni sulla proprietà il calcolo non li vede.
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
    public function __construct(private readonly CompanyAggregationService $aggregation) {}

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
        $esercizi = ClientFinancial::query()
            ->where('client_id', $client->id)
            ->orderByDesc('year')
            ->get()
            ->filter(fn (ClientFinancial $row): bool => $row->isUsableForSizing())
            ->values();

        /** @var ClientFinancial|null $financial */
        $financial = $esercizi->first();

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
                return $this->withAggregate($client, [
                    'class' => $class,
                    'year' => (int) $financial->year,
                    'reason' => sprintf(
                        'Esercizio %d: %s ULA, %s di fatturato, %s di attivo.',
                        $financial->year,
                        rtrim(rtrim(number_format($ula, 2, ',', '.'), '0'), ','),
                        $revenue === null ? 'dato assente' : number_format($revenue, 0, ',', '.').' EUR',
                        $balance === null ? 'dato assente' : number_format($balance, 0, ',', '.').' EUR'
                    ),

                    // La regola dei due esercizi consecutivi: non cambia la
                    // classe, dice se il cambio e' consolidato.
                    'consolidation' => $this->consolidation($esercizi, $class),
                ]);
            }
        }

        // Nessuna classe PMI applicabile: grande impresa.
        return $this->withAggregate($client, [
            'class' => CompanySizeClass::Grande,
            'year' => (int) $financial->year,
            'reason' => sprintf(
                'Esercizio %d: i parametri superano le soglie delle PMI.',
                $financial->year
            ),
            'consolidation' => $this->consolidation($esercizi, CompanySizeClass::Grande),
        ]);
    }

    /**
     * Applica i dati di gruppo, quando si può.
     *
     * Le soglie si applicano ai dati **aggregati** con associate e collegate,
     * non a quelli della singola impresa: una micro collegata a una grande non
     * è micro. Ma l'aggregazione vale solo se è **completa**.
     *
     * Tre esiti, e la distinzione è tutto:
     *
     * - **nessuna partecipazione rilevante** → la classe della singola impresa
     *   è anche quella di gruppo;
     * - **gruppo completo** → la classe diventa quella aggregata, e si dice da
     *   dove viene;
     * - **gruppo incompleto** (manca un bilancio) → la classe **resta** quella
     *   della singola impresa e lo si dichiara. Usare un totale più basso del
     *   vero classificherebbe l'impresa troppo in basso: l'errore di partenza,
     *   con l'aggravante di sembrare calcolato.
     *
     * La partecipazione pubblica ≥ 25% vince su tutto: l'impresa non è PMI
     * qualunque siano i numeri (Allegato I art. 3 par. 4).
     *
     * @param  array<string, mixed>  $esito
     * @return array<string, mixed>
     */
    private function withAggregate(Client $client, array $esito): array
    {
        $gruppo = $this->aggregation->forClient($client, $esito['year'] ?? null);

        $esito['aggregate'] = $gruppo;

        if ($gruppo['public_ownership']['excludes_sme'] === true) {
            $esito['class'] = CompanySizeClass::Grande;
            $esito['class_source'] = 'public_ownership';
            $esito['reason'] = $gruppo['note'];

            return $esito;
        }

        if ($gruppo['has_relations'] === false) {
            $esito['class_source'] = 'single';

            return $esito;
        }

        if ($gruppo['complete'] === true && $gruppo['class_on_aggregate'] !== null) {
            $aggregata = CompanySizeClass::tryFrom((string) $gruppo['class_on_aggregate']);

            if ($aggregata !== null) {
                $esito['class_before_aggregation'] = $esito['class']->value;
                $esito['class'] = $aggregata;
                $esito['class_source'] = 'aggregate';
                $esito['reason'] = sprintf(
                    '%s Con i dati di gruppo (%s ULA, %s di fatturato, %s di attivo) la '
                    .'classe è «%s».',
                    $esito['reason'],
                    rtrim(rtrim(number_format((float) $gruppo['aggregated']['employees_ula'], 2, ',', '.'), '0'), ','),
                    number_format((float) $gruppo['aggregated']['revenue'], 0, ',', '.').' EUR',
                    number_format((float) $gruppo['aggregated']['balance_sheet_total'], 0, ',', '.').' EUR',
                    $aggregata->label()
                );
            }

            return $esito;
        }

        $esito['class_source'] = 'single_incomplete_group';
        $esito['reason'] = $esito['reason'].' '.$gruppo['note'];

        return $esito;
    }

    /**
     * La regola dei DUE ESERCIZI CONSECUTIVI.
     *
     * Validata il 26/11/2026 (Allegato I Reg. UE 651/2014 art. 4 par. 2;
     * Guida dell'utente alla definizione di PMI, p. 14): la qualifica di
     * micro, piccola o media si acquisisce o si perde **solo** se le soglie
     * sono superate, o rientrate, per due esercizi contabili consecutivi.
     *
     * Guardare il solo ultimo bilancio è quindi sbagliato, ed è quello che il
     * sistema faceva: un'azienda cresciuta in un anno risultava già di classe
     * superiore, si presentava con l'intensità di aiuto più bassa e ci
     * perdeva; nel verso opposto, una appena rientrata sotto le soglie
     * risultava PMI quando non lo era ancora — e quella domanda cade in
     * istruttoria.
     *
     * Questo metodo NON cambia la classe: ne dichiara il consolidamento. La
     * classe resta quella dell'ultimo esercizio, e qui si dice se è
     * consolidata, se aspetta il secondo esercizio, o se non si può sapere
     * perché manca lo storico. La decisione resta a una persona, perché
     * l'eccezione dei cambi di proprietà — fusione, acquisizione, ingresso in
     * un gruppo — rende il cambio immediato, e il sistema non sa se c'è stata.
     *
     * @param  Collection<int, ClientFinancial>  $esercizi
     * @return array<string, mixed>
     */
    private function consolidation($esercizi, CompanySizeClass $classe): array
    {
        $ultimo = $esercizi->first();

        if ($ultimo === null) {
            return ['confirmed' => false, 'reason' => 'Nessun esercizio utilizzabile.'];
        }

        $precedente = $esercizi->get(1);

        if ($precedente === null) {
            /*
             * Un solo bilancio non è un errore: le imprese nuove non ne hanno.
             * Ma va detto che la classe non è consolidata, perché chi legge
             * «micro» non immagina che manchi metà della verifica.
             */
            return [
                'confirmed' => false,
                'years_available' => 1,
                'reason' => sprintf(
                    'Un solo esercizio utilizzabile (%d). La qualifica si consolida su DUE '
                    .'esercizi consecutivi: serve anche il bilancio precedente. Per '
                    .'un impresa nuova la stima in buona fede è ammessa.',
                    $ultimo->year
                ),
            ];
        }

        $classePrecedente = $this->classFor($precedente);

        if ($classePrecedente === null) {
            return [
                'confirmed' => false,
                'years_available' => $esercizi->count(),
                'reason' => sprintf(
                    'L esercizio %d non ha i dati per calcolare la classe: il '
                    .'consolidamento non si può verificare.',
                    $precedente->year
                ),
            ];
        }

        if ($classePrecedente === $classe) {
            return [
                'confirmed' => true,
                'years_available' => $esercizi->count(),
                'years' => [(int) $ultimo->year, (int) $precedente->year],
                'reason' => sprintf(
                    'Stessa classe in due esercizi consecutivi (%d e %d): qualifica consolidata.',
                    $ultimo->year,
                    $precedente->year
                ),
            ];
        }

        /*
         * Il cambio NON è ancora effettivo, e questa è la frase che cambia una
         * decisione: dato per fatto, si presenta una domanda con l'intensità
         * sbagliata.
         */
        return [
            'confirmed' => false,
            'years_available' => $esercizi->count(),
            'previous_class' => $classePrecedente->value,
            'years' => [(int) $ultimo->year, (int) $precedente->year],
            'reason' => sprintf(
                'Nell esercizio %d la classe era «%s», nel %d è «%s»: il cambio NON è '
                .'ancora consolidato e serve un secondo esercizio. Fino ad allora vale la '
                .'classe precedente, salvo che il cambio derivi da un operazione sulla '
                .'proprietà (fusione, acquisizione, ingresso in un gruppo): in quel caso '
                .'è immediato, e lo sa solo chi segue l azienda.',
                $precedente->year,
                $classePrecedente->label(),
                $ultimo->year,
                $classe->label()
            ),
        ];
    }

    /**
     * La classe di un singolo esercizio, con le stesse soglie.
     *
     * Estratto per poter confrontare due esercizi senza duplicare il
     * confronto: due copie delle soglie sarebbero divergite al primo
     * aggiornamento normativo.
     */
    private function classFor(ClientFinancial $financial): ?CompanySizeClass
    {
        if (! $financial->isUsableForSizing()) {
            return null;
        }

        /** @var array<string, array<string, float|int>> $thresholds */
        $thresholds = (array) config('finanza.company_size.thresholds', []);

        $ula = (float) $financial->employees_ula;

        foreach ($thresholds as $key => $limits) {
            $class = CompanySizeClass::tryFrom($key);

            if ($class === null) {
                continue;
            }

            // «Meno di», non «fino a»: con 10,00 ULA l'impresa è già piccola.
            if ($ula >= (float) ($limits['max_employees_ula'] ?? 0)) {
                continue;
            }

            $revenueOk = $financial->revenue !== null
                && $financial->revenue <= (float) ($limits['max_revenue'] ?? 0);

            $balanceOk = $financial->balance_sheet_total !== null
                && $financial->balance_sheet_total <= (float) ($limits['max_balance_sheet_total'] ?? 0);

            if ($revenueOk || $balanceOk) {
                return $class;
            }
        }

        return CompanySizeClass::Grande;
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

        /*
         * Il plafond si conta sull'IMPRESA UNICA, non sul singolo cliente.
         *
         * Comprende le imprese legate da una relazione di controllo, in
         * modo transitivo, e non le associate (Reg. UE 2023/2831 art. 2 par.
         * 2). Contando solo il cliente il consumo risultava più basso del
         * vero: capienza dichiarata che non c'era, aiuto chiesto e ottenuto, e
         * il superamento scoperto dopo - a revoca con interessi, perché il RNA
         * il plafond lo calcola a livello di impresa unica.
         */
        $impresaUnica = $this->aggregation->singleUndertaking($client);

        /*
         * Il periodo NON e' lo stesso per tutti i settori.
         *
         * Generale, agricoltura e SIEG: 36 mesi mobili. Pesca: tre ESERCIZI
         * FINANZIARI dell'impresa. Si calcolano prima tutte le finestre, poi
         * si interroga una volta sola sulla piu' larga: due query sarebbero
         * due verita' sullo stesso registro, e la prima a cambiare lascerebbe
         * l'altra indietro.
         */
        $finestre = [];

        foreach (array_keys($ceilings) as $sector) {
            $finestre[$sector] = $this->periodFor($client, (string) $sector, $reference, $months);
        }

        $piuLontana = collect($finestre)
            ->map(fn (array $finestra): Carbon => $finestra['from'])
            ->sortBy(fn (Carbon $data): string => $data->toDateString())
            ->first() ?? $reference->copy()->subMonths($months);

        $aids = ClientStateAid::query()
            ->whereIn('client_id', $impresaUnica['client_ids'])
            ->deMinimis()
            ->grantedBetween($piuLontana, $reference)
            ->get();

        $status = [];

        foreach ($ceilings as $sector => $ceiling) {
            $finestra = $finestre[$sector];

            /*
             * Il filtro per settore e' anche un filtro per finestra.
             *
             * La query ha preso la finestra piu' larga: senza questo secondo
             * taglio un aiuto ittico di quattro anni fa consumerebbe il
             * plafond della pesca perche' rientra nei 36 mesi di un altro
             * settore.
             */
            $delSettore = $aids
                ->where('de_minimis_sector', $sector)
                ->filter(fn (ClientStateAid $aiuto): bool => $aiuto->granted_at !== null
                    && $aiuto->granted_at->betweenIncluded($finestra['from'], $finestra['to']));

            $used = (float) $delSettore->sum('amount');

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
                'period_months' => $finestra['months'],
                'period_from' => $finestra['from']->toDateString(),
                'period_to' => $finestra['to']->toDateString(),
                'period_mode' => $finestra['mode'],
                'period_note' => $finestra['note'],
                'exceeded' => $used > $ceiling,
                'near_ceiling' => $percent >= $warnPercent && $used <= $ceiling,
                'aid_count' => $delSettore->count(),

                // I massimali sono un dato normativo non verificato: va detto
                // a chi legge il numero.
                'validation_state' => (string) config('finanza.de_minimis.validation_state', 'da_validare'),

                /*
                 * Su quante imprese è contato, e se il conto è ricostruibile.
                 *
                 * Sta dentro ogni settore e non accanto perché questo array è
                 * indicizzato per settore: una chiave di altro tipo al primo
                 * livello finirebbe nei cicli che lo scorrono come se fosse un
                 * settore.
                 */
                'single_undertaking' => $impresaUnica,
            ];
        }

        return $this->withCumulation($status);
    }

    /**
     * La finestra su cui si somma il de minimis, per settore.
     *
     * Due modi, e la norma non li mescola:
     *
     * - **mobile**: N mesi a ritroso dalla data della nuova concessione.
     *   Generale, agricoltura, SIEG;
     * - **a esercizi**: gli ultimi tre esercizi finanziari dell'impresa. Pesca
     *   e acquacoltura (Reg. UE 717/2014 art. 3 par. 2).
     *
     * Perché la differenza conta
     * --------------------------
     * Un'impresa che chiude il 30 giugno, il 1° luglio è nel suo esercizio
     * successivo: un aiuto di 35 mesi fa, dentro i 36 mesi mobili, può essere
     * **fuori** dai tre esercizi — e, nel verso che fa danno, un aiuto di 38
     * mesi fa può essere **dentro** il terzo esercizio mentre il conteggio
     * mobile lo ha già dimenticato. Lì la capienza dichiarata non esiste.
     *
     * La chiusura assunta
     * -------------------
     * Quando l'anagrafica non dichiara la data di chiusura si assume il 31/12,
     * che è il caso di quasi tutte le società italiane, e **lo si dice** nella
     * nota. Un'assunzione dichiarata si corregge; una nascosta diventa un
     * numero che nessuno mette in dubbio.
     *
     * @return array{from: Carbon, to: Carbon, months: int|null, mode: string, note: string}
     */
    private function periodFor(Client $client, string $sector, Carbon $reference, int $months): array
    {
        /** @var array<string, string> $modi */
        $modi = (array) config('finanza.de_minimis.period_mode', []);

        $modo = $modi[$sector] ?? 'rolling';

        if ($modo !== 'fiscal_years') {
            return [
                'from' => $reference->copy()->subMonths($months),
                'to' => $reference->copy(),
                'months' => $months,
                'mode' => 'rolling',
                'note' => sprintf('Periodo mobile di %d mesi a ritroso da oggi.', $months),
            ];
        }

        $esercizi = max(1, (int) config('finanza.de_minimis.period_fiscal_years', 3));

        [$mese, $giorno, $assunta] = $this->fiscalYearEnd($client);

        /*
         * La chiusura dell'esercizio in corso.
         *
         * Si parte dalla chiusura che cade nell'anno di riferimento: se è già
         * passata, l'esercizio in corso è quello che chiude l'anno dopo.
         */
        $chiusura = Carbon::create($reference->year, $mese, $giorno)?->startOfDay()
            ?? $reference->copy()->endOfYear();

        if ($chiusura->lessThan($reference)) {
            $chiusura = $chiusura->copy()->addYear();
        }

        // L'esercizio in corso inizia il giorno dopo la chiusura precedente.
        $inizioCorrente = $chiusura->copy()->subYear()->addDay();

        $inizio = $inizioCorrente->copy()->subYears($esercizi - 1);

        return [
            'from' => $inizio,
            'to' => $reference->copy(),
            'months' => null,
            'mode' => 'fiscal_years',
            'note' => sprintf(
                "Ultimi %d esercizi finanziari dell'impresa, dal %s (esercizio in corso "
                .'dal %s, chiusura al %02d/%02d).%s',
                $esercizi,
                $inizio->format('d/m/Y'),
                $inizioCorrente->format('d/m/Y'),
                $giorno,
                $mese,
                $assunta
                    ? " Data di chiusura ASSUNTA al 31/12: se l'esercizio chiude in "
                        ."un'altra data, il periodo cambia e va dichiarata in anagrafica."
                    : ''
            ),
        ];
    }

    /**
     * Mese e giorno di chiusura dell'esercizio, e se sono assunti.
     *
     * @return array{0: int, 1: int, 2: bool}
     */
    private function fiscalYearEnd(Client $client): array
    {
        /** @var array<string, int> $predefinita */
        $predefinita = (array) config('finanza.de_minimis.default_fiscal_year_end', []);

        $mese = $client->fiscal_year_end_month;
        $giorno = $client->fiscal_year_end_day;

        if ($mese === null || $giorno === null) {
            return [
                (int) ($predefinita['month'] ?? 12),
                (int) ($predefinita['day'] ?? 31),
                true,
            ];
        }

        return [(int) $mese, (int) $giorno, false];
    }

    /**
     * Aggiunge il tetto COMUNE dove la norma lo prevede.
     *
     * Gli aiuti agricoli e ittici consumano anche il plafond generale: il loro
     * massimale di settore è un sotto-limite dentro i 300.000, non un plafond
     * parallelo. Contando solo per settore, un'azienda con 50.000 agricoli e
     * 280.000 generali risultava capiente su entrambi i contatori **e aveva
     * sfondato di 30.000** il tetto combinato — che è l'errore che si scopre
     * al diniego.
     *
     * Il cumulo si **aggiunge** e non sostituisce: il sotto-limite di settore
     * resta e va rispettato anche lui. Due vincoli, entrambi veri.
     *
     * Validato il 26/11/2026 (Reg. UE 2023/2831 art. 5; Reg. 1408/2013;
     * Reg. 717/2014). Il SIEG non confluisce da nessuna parte.
     *
     * @param  array<string, array<string, mixed>>  $status
     * @return array<string, array<string, mixed>>
     */
    private function withCumulation(array $status): array
    {
        /** @var array<string, string> $cumuli */
        $cumuli = (array) config('finanza.de_minimis.cumulates_into', []);

        foreach ($status as $settore => $dati) {
            $verso = $cumuli[$settore] ?? null;

            if ($verso === null || ! isset($status[$verso])) {
                $status[$settore]['cumulates_into'] = null;
                $status[$settore]['combined'] = null;

                continue;
            }

            $tetto = (float) $status[$verso]['ceiling'];

            /*
             * Il consumo del tetto comune: questo settore, quello in cui
             * confluisce, e gli altri che confluiscono nello stesso.
             *
             * Non si somma tutto con tutto: sommare anche il SIEG darebbe una
             * capienza più bassa del vero e farebbe rinunciare a domande
             * legittime.
             */
            $usatoComune = (float) $dati['used'] + (float) $status[$verso]['used'];

            foreach ($cumuli as $altro => $destinazione) {
                if ($altro !== $settore && $destinazione === $verso && isset($status[$altro])) {
                    $usatoComune += (float) $status[$altro]['used'];
                }
            }

            $status[$settore]['cumulates_into'] = $verso;
            $status[$settore]['combined'] = [
                'sector' => $verso,
                'sector_label' => $status[$verso]['sector_label'] ?? $verso,
                'ceiling' => $tetto,
                'used' => round($usatoComune, 2),
                'remaining' => round(max(0.0, $tetto - $usatoComune), 2),
                'used_percent' => $tetto > 0 ? round($usatoComune / $tetto * 100, 1) : 0.0,
                'exceeded' => $usatoComune > $tetto,
                'note' => sprintf(
                    'Gli aiuti di questo settore consumano anche il plafond %s: il '
                    .'massimale di settore è un sotto-limite dentro i %s euro, non un '
                    .'plafond a parte.',
                    mb_strtolower((string) ($status[$verso]['sector_label'] ?? $verso)),
                    number_format($tetto, 0, ',', '.')
                ),
            ];
        }

        /*
         * Sul plafond che riceve si dice quanto se ne sta mangiando il resto.
         *
         * Chi guarda il generale deve vedere che non è tutto suo: 50.000 di
         * agricolo lo riducono, e senza questa riga «rimangono 300.000» è
         * falso.
         */
        foreach (array_unique(array_values($cumuli)) as $destinazione) {
            if (! isset($status[$destinazione])) {
                continue;
            }

            $daAltri = 0.0;

            foreach ($cumuli as $settore => $verso) {
                if ($verso === $destinazione && isset($status[$settore])) {
                    $daAltri += (float) $status[$settore]['used'];
                }
            }

            $tetto = (float) $status[$destinazione]['ceiling'];
            $proprio = (float) $status[$destinazione]['used'];

            $status[$destinazione]['consumed_by_other_sectors'] = round($daAltri, 2);

            $status[$destinazione]['combined'] = $daAltri <= 0.009 ? null : [
                'sector' => $destinazione,
                'sector_label' => $status[$destinazione]['sector_label'] ?? $destinazione,
                'ceiling' => $tetto,
                'used' => round($proprio + $daAltri, 2),
                'remaining' => round(max(0.0, $tetto - $proprio - $daAltri), 2),
                'used_percent' => $tetto > 0
                    ? round(($proprio + $daAltri) / $tetto * 100, 1)
                    : 0.0,
                'exceeded' => ($proprio + $daAltri) > $tetto,
                'note' => sprintf(
                    'Di questo plafond %s euro sono consumati da aiuti agricoli o '
                    .'ittici, che confluiscono qui.',
                    number_format($daAltri, 0, ',', '.')
                ),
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

        /*
         * Il tetto comune e' il SECONDO vincolo, e va controllato anche lui.
         *
         * Un nuovo aiuto agricolo da 20.000 puo' starci nel sotto-limite di
         * 50.000 e sfondare i 300.000 comuni. Controllando solo il settore si
         * sarebbe risposto «ci sta» a una domanda che non ci sta — e lo si
         * sarebbe scoperto al diniego.
         */
        $comune = $sectorStatus['combined'] ?? null;
        $comuneSfonda = false;
        $comuneProiettato = null;

        if ($comune !== null) {
            $comuneProiettato = (float) $comune['used'] + $newAmount;
            $comuneSfonda = $comuneProiettato > (float) $comune['ceiling'];
        }

        $sfondaQualcosa = $exceeds || $comuneSfonda;

        $messaggio = match (true) {
            $exceeds && $comuneSfonda => sprintf(
                'Con questa agevolazione si supererebbero SIA il massimale di settore '
                .'(%s EUR, di circa %s) SIA il plafond comune di %s EUR (di circa %s). '
                .'Verifica il registro degli aiuti prima di procedere.',
                number_format($sectorStatus['ceiling'], 0, ',', '.'),
                number_format($projected - $sectorStatus['ceiling'], 0, ',', '.'),
                number_format((float) $comune['ceiling'], 0, ',', '.'),
                number_format($comuneProiettato - (float) $comune['ceiling'], 0, ',', '.')
            ),

            /*
             * Il periodo si DICE, non si assume in mesi.
             *
             * Per la pesca sono tre esercizi finanziari e `period_months` e'
             * nullo: con un %d avrebbe stampato «su 0 mesi», che e' il tipo di
             * numero che nessuno mette in dubbio perche' sembra un dettaglio.
             */
            $exceeds => sprintf(
                'Con questa agevolazione il massimale di settore (%s EUR) verrebbe '
                .'superato di circa %s EUR. %s Verifica il registro degli aiuti prima '
                .'di procedere.',
                number_format($sectorStatus['ceiling'], 0, ',', '.'),
                number_format($projected - $sectorStatus['ceiling'], 0, ',', '.'),
                (string) $sectorStatus['period_note']
            ),

            /*
             * Il caso che prima passava in silenzio.
             *
             * Sta nel sotto-limite di settore e sfonda il tetto comune: e'
             * precisamente la combinazione che il conteggio per settore non
             * vedeva.
             */
            $comuneSfonda => sprintf(
                'Nel massimale di settore ci sta, ma gli aiuti di questo settore '
                .'consumano anche il plafond %s: il totale arriverebbe a %s EUR su un '
                .'tetto di %s, cioe'."'".' circa %s EUR di troppo.',
                mb_strtolower((string) $comune['sector_label']),
                number_format($comuneProiettato, 0, ',', '.'),
                number_format((float) $comune['ceiling'], 0, ',', '.'),
                number_format($comuneProiettato - (float) $comune['ceiling'], 0, ',', '.')
            ),

            default => sprintf(
                'Dopo questa agevolazione resterebbero circa %s EUR di plafond de minimis%s.',
                number_format($sectorStatus['ceiling'] - $projected, 0, ',', '.'),
                $comune === null
                    ? ''
                    : sprintf(
                        ' di settore, e %s EUR sul plafond comune',
                        number_format((float) $comune['ceiling'] - $comuneProiettato, 0, ',', '.')
                    )
            ),
        };

        /** @var array<string, mixed> $impresaUnica */
        $impresaUnica = $sectorStatus['single_undertaking'];

        /*
         * Il gruppo non ricostruibile cambia il senso della risposta.
         *
         * «Resterebbero 120.000» calcolato su una collegata di cui non
         * sappiamo gli aiuti non è un residuo: è un residuo massimo. La
         * differenza decide se si presenta la domanda, e sta nella frase, non
         * in un campo che nessuno legge.
         */
        if ($impresaUnica['complete'] === false) {
            $messaggio .= sprintf(
                ' ATTENZIONE: %d collegat%s (%s) non %s in anagrafica, quindi i loro '
                .'aiuti de minimis non sono contati. Il consumo reale è PIÙ ALTO di '
                ."questo, e il RNA conta il plafond sull'impresa unica.",
                count($impresaUnica['unresolved']),
                count($impresaUnica['unresolved']) === 1 ? 'a' : 'e',
                implode(', ', $impresaUnica['unresolved']),
                count($impresaUnica['unresolved']) === 1 ? 'è' : 'sono'
            );
        } elseif ($impresaUnica['is_group'] === true) {
            $messaggio .= sprintf(
                " Conteggio sull'impresa unica: %d imprese (%s).",
                $impresaUnica['members'],
                implode(', ', array_values($impresaUnica['names']))
            );
        }

        return [
            'checked' => true,
            'sector' => $sector,
            'sector_label' => $sectorStatus['sector_label'],
            'single_undertaking' => $impresaUnica,
            'ceiling' => $sectorStatus['ceiling'],
            'already_used' => $sectorStatus['used'],
            'new_amount' => round($newAmount, 2),
            'projected' => round($projected, 2),
            'exceeds' => $sfondaQualcosa,
            'exceeds_sector' => $exceeds,
            'exceeds_combined' => $comuneSfonda,
            'overflow' => $exceeds ? round($projected - $sectorStatus['ceiling'], 2) : 0.0,
            'remaining_after' => $exceeds ? 0.0 : round($sectorStatus['ceiling'] - $projected, 2),

            'combined' => $comune === null ? null : [
                'sector_label' => $comune['sector_label'],
                'ceiling' => (float) $comune['ceiling'],
                'already_used' => (float) $comune['used'],
                'projected' => round((float) $comuneProiettato, 2),
                'exceeds' => $comuneSfonda,
                'overflow' => $comuneSfonda
                    ? round($comuneProiettato - (float) $comune['ceiling'], 2)
                    : 0.0,
            ],

            'message' => $messaggio,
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
