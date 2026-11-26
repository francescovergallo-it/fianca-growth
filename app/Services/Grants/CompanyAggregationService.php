<?php

namespace App\Services\Grants;

use App\Enums\CompanySizeClass;
use App\Models\Client;
use App\Models\ClientFinancial;
use App\Models\ClientParticipation;
use App\Models\ClientPerson;
use Illuminate\Support\Collection;

/**
 * Dati di gruppo: associate pro quota, collegate al 100%.
 *
 * Perché esiste
 * -------------
 * Le soglie dimensionali si applicano ai dati **aggregati**, non a quelli
 * della singola impresa. Finché l'aggregazione mancava, una micro collegata a
 * una grande risultava micro, si presentava con l'intensità di aiuto della
 * micro, e la domanda cadeva in istruttoria. È il danno che la validazione del
 * 26/11/2026 ha indicato come il più concreto.
 *
 * La sequenza, dalle fonti
 * ------------------------
 * 1. per ogni partecipazione, a monte e a valle, si prende la percentuale
 *    **più alta** fra capitale e diritti di voto;
 * 2. si classifica: **collegata** se c'è una relazione di controllo — e tre
 *    delle quattro non dipendono dalla percentuale — altrimenti **associata**
 *    se ≥ 25%, altrimenti ininfluente. Gli investitori esclusi non fanno
 *    scattare l'associazione fino al 50%;
 * 3. dati di gruppo = dati propri + **100%** di ogni collegata (diretta e
 *    indiretta) + **quota %** di ogni associata di primo livello;
 * 4. le soglie si applicano al risultato.
 *
 * *Allegato I Reg. (UE) 651/2014 artt. 3 e 6; DM 18/04/2005 art. 3; Guida
 * dell'utente alla definizione di PMI (2020), pp. 16-23.*
 *
 * Quello che questo servizio NON fa, e perché
 * -------------------------------------------
 * **Non sostituisce la classe quando i dati non sono completi.** Se di una
 * collegata non abbiamo il bilancio, il totale di gruppo è più basso del vero:
 * usarlo per classificare ricreerebbe esattamente l'errore che si vuole
 * togliere, con l'aggravante di sembrare calcolato. In quel caso dichiara
 * `complete: false`, elenca chi manca, e la classe resta quella della singola
 * impresa — dichiarata come tale.
 *
 * **Non risolve i rapporti tramite persone fisiche.** Due imprese controllate
 * dalla stessa persona sono collegate se operano su mercati contigui, e il
 * criterio operativo del DM (stessa divisione ATECO, oppure una fattura
 * all'altra ≥ 25% del fatturato) richiede dati che non abbiamo su un soggetto
 * esterno. Si segnala il sospetto a una persona invece di dedurlo.
 */
class CompanyAggregationService
{
    /** Oltre questa quota si è associati (se non c'è controllo). */
    private const ASSOCIATE_THRESHOLD = 25.0;

    /** Oltre questa quota c'è controllo per via della maggioranza dei voti. */
    private const CONTROL_THRESHOLD = 50.0;

    /** Quota pubblica che esclude dalla qualifica di PMI. */
    private const PUBLIC_THRESHOLD = 25.0;

    /**
     * Il quadro di gruppo di un cliente.
     *
     * @return array<string, mixed>
     */
    public function forClient(Client $client, ?int $year = null): array
    {
        $proprio = $this->ownFinancial($client, $year);

        $relazioni = $this->relations($client);

        $pubblico = $this->publicOwnership($client);

        $contributi = [];
        $mancanti = [];

        foreach ($relazioni as $relazione) {
            if ($relazione['type'] === 'ininfluente') {
                continue;
            }

            $dati = $relazione['client_id'] === null
                ? null
                : $this->ownFinancial(
                    Client::query()->find($relazione['client_id']),
                    $proprio === null ? $year : (int) $proprio->year
                );

            if ($dati === null) {
                /*
                 * Senza il bilancio della collegata il gruppo è incompleto.
                 *
                 * Si registra chi manca e si va avanti: il totale parziale
                 * serve a far vedere l'ordine di grandezza, ma NON classifica.
                 */
                $mancanti[] = [
                    'name' => $relazione['name'],
                    'type' => $relazione['type'],
                    'reason' => $relazione['client_id'] === null
                        ? 'non è un cliente della piattaforma: i suoi dati non ci sono'
                        : 'nessun bilancio utilizzabile in archivio',
                ];

                continue;
            }

            // Collegate al 100%, associate pro quota.
            $quota = $relazione['type'] === 'collegata'
                ? 100.0
                : $relazione['percent'];

            $contributi[] = [
                'name' => $relazione['name'],
                'type' => $relazione['type'],
                'share_percent' => round($quota, 2),
                'year' => (int) $dati->year,
                'employees_ula' => round((float) $dati->employees_ula * $quota / 100, 2),
                'revenue' => round((float) ($dati->revenue ?? 0) * $quota / 100, 2),
                'balance_sheet_total' => round((float) ($dati->balance_sheet_total ?? 0) * $quota / 100, 2),
            ];
        }

        $totali = [
            'employees_ula' => (float) ($proprio->employees_ula ?? 0),
            'revenue' => (float) ($proprio->revenue ?? 0),
            'balance_sheet_total' => (float) ($proprio->balance_sheet_total ?? 0),
        ];

        foreach ($contributi as $contributo) {
            $totali['employees_ula'] += $contributo['employees_ula'];
            $totali['revenue'] += $contributo['revenue'];
            $totali['balance_sheet_total'] += $contributo['balance_sheet_total'];
        }

        $totali = array_map(fn (float $v): float => round($v, 2), $totali);

        $rilevanti = array_values(array_filter(
            $relazioni,
            fn (array $r): bool => $r['type'] !== 'ininfluente'
        ));

        $completo = $mancanti === [] && $proprio !== null;

        return [
            'has_relations' => $rilevanti !== [],
            'relations' => $relazioni,
            'contributions' => $contributi,
            'missing' => $mancanti,
            'complete' => $completo,

            'own' => $proprio === null ? null : [
                'year' => (int) $proprio->year,
                'employees_ula' => (float) $proprio->employees_ula,
                'revenue' => $proprio->revenue,
                'balance_sheet_total' => $proprio->balance_sheet_total,
            ],

            'aggregated' => $totali,

            /*
             * La classe sui dati di gruppo, solo se il gruppo è completo.
             *
             * Nulla quando manca un bilancio: un numero più basso del vero
             * classificherebbe l'impresa troppo in basso, cioè l'errore di
             * partenza travestito da calcolo.
             */
            'class_on_aggregate' => $completo && $rilevanti !== []
                ? $this->classify($totali)->value
                : null,

            /*
             * Partecipazione pubblica: fuori da qualunque formula.
             *
             * Allegato I art. 3 par. 4: dal 25% l'impresa non è PMI,
             * qualunque siano i numeri. Gli investitori esclusi non contano.
             */
            'public_ownership' => $pubblico,

            'note' => $this->note($rilevanti, $mancanti, $pubblico, $proprio !== null),
        ];
    }

    /**
     * Le relazioni rilevanti, classificate.
     *
     * @return array<int, array<string, mixed>>
     */
    public function relations(Client $client): array
    {
        $righe = [];

        /** @var Collection<int, ClientParticipation> $partecipazioni */
        $partecipazioni = $client->participations()->get();

        foreach ($partecipazioni as $partecipazione) {
            $percentuale = $partecipazione->effectivePercent();

            $tipo = $this->classifyRelation($partecipazione, $percentuale);

            $righe[] = [
                'id' => $partecipazione->id,
                'name' => $partecipazione->participated_name,
                'client_id' => $partecipazione->participated_client_id,
                'direction' => $partecipazione->direction,
                'percent' => round($percentuale, 2),
                'percent_source' => $partecipazione->voting_percent !== null
                    && (float) $partecipazione->voting_percent > (float) $partecipazione->ownership_percent
                    ? 'diritti di voto'
                    : 'capitale',

                // I voti non dichiarati non si assumono uguali alle quote: lo
                // si dice, invece di far sembrare la classificazione completa.
                'voting_declared' => $partecipazione->voting_percent !== null,

                'has_control' => (bool) $partecipazione->has_control,
                'is_public_entity' => (bool) $partecipazione->is_public_entity,
                'investor_exception' => $partecipazione->investorExceptionLabel(),
                'type' => $tipo,
                'declared_type' => $partecipazione->relation_type,

                /*
                 * Quando la classificazione calcolata non coincide con quella
                 * scritta da una persona, si dicono entrambe.
                 *
                 * Sovrascrivere la persona sarebbe sbagliato: lei può sapere
                 * di un patto fra soci che il sistema non vede. Tacere la
                 * differenza sarebbe peggio.
                 */
                'differs_from_declared' => $partecipazione->relation_type !== null
                    && $partecipazione->relation_type !== $tipo,
            ];
        }

        return $righe;
    }

    /**
     * Collegata, associata o ininfluente.
     *
     * Il **controllo di fatto** decide: tre delle quattro relazioni di
     * collegamento non dipendono dalla percentuale (nomina della maggioranza
     * degli amministratori, influenza dominante per contratto o statuto,
     * accordi fra soci). Per questo `has_control` porta a «collegata» anche
     * sotto il 50%.
     */
    private function classifyRelation(ClientParticipation $partecipazione, float $percentuale): string
    {
        if ($partecipazione->has_control === true || $percentuale > self::CONTROL_THRESHOLD) {
            return 'collegata';
        }

        if ($percentuale < self::ASSOCIATE_THRESHOLD) {
            return 'ininfluente';
        }

        /*
         * L'investitore escluso non fa scattare l'associazione fino al 50%.
         *
         * Senza questa riga un fondo al 30% trasformerebbe l'azienda in
         * associata e ne gonfierebbe i dati di gruppo: l'errore nel verso
         * opposto, che fa perdere l'agevolazione a chi ne ha diritto.
         */
        if ($partecipazione->isExcludedInvestor() && $percentuale <= self::CONTROL_THRESHOLD) {
            return 'ininfluente';
        }

        return 'associata';
    }

    /**
     * La quota in mano a enti pubblici, e se esclude dalle PMI.
     *
     * Si contano le partecipazioni **in entrata** marcate come ente pubblico,
     * più i soci persona fisica non c'entrano: un ente pubblico non è una
     * persona fisica.
     *
     * @return array<string, mixed>
     */
    public function publicOwnership(Client $client): array
    {
        $pubbliche = $client->participations()
            ->where('is_public_entity', true)
            ->where('direction', ClientParticipation::DIRECTION_IN)
            ->get();

        $quota = 0.0;
        $nomi = [];

        foreach ($pubbliche as $partecipazione) {
            if ($partecipazione->isExcludedInvestor()) {
                // Le società pubbliche di partecipazione e gli enti locali
                // piccoli sono fra le eccezioni: non escludono.
                continue;
            }

            $quota += $partecipazione->effectivePercent();
            $nomi[] = $partecipazione->participated_name;
        }

        return [
            'percent' => round($quota, 2),
            'entities' => $nomi,
            'excludes_sme' => $quota >= self::PUBLIC_THRESHOLD,
        ];
    }

    /**
     * La classe che corrisponde a un insieme di dati.
     *
     * Usa le stesse soglie del calcolo sulla singola impresa: due copie del
     * confronto sarebbero divergite al primo aggiornamento normativo.
     *
     * @param  array<string, float>  $dati
     */
    private function classify(array $dati): CompanySizeClass
    {
        /** @var array<string, array<string, float|int>> $soglie */
        $soglie = (array) config('finanza.company_size.thresholds', []);

        $ula = (float) $dati['employees_ula'];

        foreach ($soglie as $chiave => $limiti) {
            $classe = CompanySizeClass::tryFrom($chiave);

            if ($classe === null) {
                continue;
            }

            // «Meno di», non «fino a».
            if ($ula >= (float) ($limiti['max_employees_ula'] ?? 0)) {
                continue;
            }

            $fatturatoOk = $dati['revenue'] <= (float) ($limiti['max_revenue'] ?? 0);
            $attivoOk = $dati['balance_sheet_total'] <= (float) ($limiti['max_balance_sheet_total'] ?? 0);

            if ($fatturatoOk || $attivoOk) {
                return $classe;
            }
        }

        return CompanySizeClass::Grande;
    }

    /**
     * L'ultimo esercizio utilizzabile di un cliente.
     *
     * Con `$year` si cerca quell'anno: i dati di gruppo vanno confrontati
     * sullo **stesso esercizio**, e sommare il 2025 di una società al 2023 di
     * un'altra darebbe un totale che non esiste.
     */
    private function ownFinancial(?Client $client, ?int $year = null): ?ClientFinancial
    {
        if ($client === null) {
            return null;
        }

        $query = ClientFinancial::query()
            ->where('client_id', $client->id)
            ->orderByDesc('year');

        if ($year !== null) {
            $query->where('year', $year);
        }

        return $query->get()->first(
            fn (ClientFinancial $riga): bool => $riga->isUsableForSizing()
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $rilevanti
     * @param  array<int, array<string, mixed>>  $mancanti
     * @param  array<string, mixed>  $pubblico
     */
    private function note(array $rilevanti, array $mancanti, array $pubblico, bool $haProprio): string
    {
        if ($pubblico['excludes_sme'] === true) {
            return sprintf(
                'Partecipazione pubblica del %s%%: l\'impresa NON è una PMI, qualunque '
                .'siano i dati dimensionali (Allegato I Reg. UE 651/2014 art. 3 par. 4). '
                .'Le soglie non si applicano.',
                number_format((float) $pubblico['percent'], 2, ',', '.')
            );
        }

        if (! $haProprio) {
            return 'Manca un bilancio utilizzabile dell\'impresa: senza quello non si '
                .'aggrega niente.';
        }

        if ($rilevanti === []) {
            return 'Nessuna partecipazione rilevante: i dati di gruppo coincidono con '
                .'quelli dell\'impresa. Attenzione: valgono solo le partecipazioni '
                .'registrate, e quelle tramite persone fisiche vanno valutate a parte.';
        }

        if ($mancanti !== []) {
            return sprintf(
                'Dati di gruppo INCOMPLETI: mancano i bilanci di %d imprese su %d '
                .'(%s). Il totale qui sotto è più basso del vero e NON si usa per '
                .'classificare: la classe resta quella della singola impresa.',
                count($mancanti),
                count($rilevanti),
                implode(', ', array_column($mancanti, 'name'))
            );
        }

        return sprintf(
            'Dati di gruppo completi su %d partecipazioni: collegate al 100%%, associate '
            .'pro quota. Restano da valutare a parte i rapporti tramite persone fisiche.',
            count($rilevanti)
        );
    }

    /**
     * L'«impresa unica»: le imprese che condividono il plafond de minimis.
     *
     * Perché non coincide con l'aggregazione dimensionale
     * ---------------------------------------------------
     * Il plafond si conta sull'impresa unica, e l'impresa unica comprende
     * **solo le imprese legate da una delle quattro relazioni di controllo** —
     * le collegate. Le **associate non entrano**: nel dimensionamento pesano
     * pro quota, qui non pesano affatto.
     *
     * Ed è **transitiva**: se A controlla B e B controlla C, tutte e tre sono
     * la stessa impresa unica, anche se fra A e C non c'è nessun rapporto
     * diretto. Per questo si cammina il grafo invece di guardare i soli
     * rapporti del cliente.
     *
     * Il verso non conta. Che sia il cliente a controllare o a essere
     * controllato, il plafond è lo stesso.
     *
     * Perché l'errore qui è il più caro di tutti
     * ------------------------------------------
     * Contando solo il singolo cliente il consumo risulta **più basso** del
     * vero: la piattaforma dichiara capienza che non c'è, l'aiuto si chiede,
     * si ottiene, e il superamento emerge dopo — a **revoca con interessi**,
     * perché il RNA il plafond lo calcola a livello di impresa unica. È il
     * verso dell'errore che non perdona: sovrastimare il consumo fa perdere
     * un'occasione, sottostimarlo fa restituire i soldi.
     *
     * Per questo, quando il gruppo non è ricostruibile, il risultato dice
     * `complete: false` ed elenca chi manca, invece di restituire un numero
     * rassicurante.
     *
     * *Reg. (UE) 2023/2831 art. 2 par. 2.*
     *
     * @return array<string, mixed>
     */
    public function singleUndertaking(Client $client): array
    {
        $trovati = [$client->id => true];
        $nomi = [];
        $irrisolti = [];

        $frontiera = [$client->id];

        /*
         * Il grafo si cammina a livelli, con un tetto di giri.
         *
         * Il tetto non è difensivismo: le partecipazioni circolari esistono
         * (A possiede B che possiede A), e senza un limite il ciclo
         * girerebbe per sempre. `$trovati` lo evita già, il tetto copre il
         * caso di dati che non ci aspettiamo.
         */
        for ($giro = 0; $giro < 10 && $frontiera !== []; $giro++) {
            $righe = ClientParticipation::query()
                ->where(function ($query) use ($frontiera): void {
                    $query->whereIn('owner_client_id', $frontiera)
                        ->orWhereIn('participated_client_id', $frontiera);
                })
                ->get();

            $prossima = [];

            foreach ($righe as $riga) {
                // Solo il controllo: le associate non fanno impresa unica.
                if ($this->classifyRelation($riga, $riga->effectivePercent()) !== 'collegata') {
                    continue;
                }

                if ($riga->participated_client_id === null) {
                    /*
                     * Una collegata che non è in anagrafica.
                     *
                     * I suoi aiuti de minimis non li possiamo contare: il
                     * plafond che mostriamo è più basso del vero, e va detto.
                     */
                    $irrisolti[$riga->participated_name] = $riga->participated_name;

                    continue;
                }

                foreach ([$riga->owner_client_id, $riga->participated_client_id] as $altro) {
                    $altro = (int) $altro;

                    if (isset($trovati[$altro])) {
                        continue;
                    }

                    $trovati[$altro] = true;
                    $prossima[] = $altro;
                }
            }

            $frontiera = $prossima;
        }

        $ids = array_map('intval', array_keys($trovati));

        if (count($ids) > 1) {
            $nomi = Client::query()
                ->whereIn('id', $ids)
                ->pluck('company_name', 'id')
                ->all();
        }

        return [
            'client_ids' => $ids,
            'names' => $nomi,
            'members' => count($ids),
            'is_group' => count($ids) > 1,
            'unresolved' => array_values($irrisolti),
            'complete' => $irrisolti === [],
        ];
    }

    /**
     * I soci persona fisica che potrebbero creare un collegamento.
     *
     * Non deduce: elenca. Due imprese controllate dalla stessa persona sono
     * collegate **se operano su mercati contigui**, e il criterio del DM
     * (stessa divisione ATECO, oppure una fattura all'altra ≥ 25% del
     * fatturato) richiede dati su imprese che non sono nostre. Dedurlo
     * produrrebbe un collegamento inventato; tacerlo lo farebbe dimenticare.
     *
     * @return array<int, array<string, mixed>>
     */
    public function naturalPersonLinks(Client $client): array
    {
        return $client->people()
            ->where('is_shareholder', true)
            ->get()
            ->filter(fn (ClientPerson $persona): bool => (float) ($persona->ownership_percent ?? 0) >= self::ASSOCIATE_THRESHOLD)
            ->map(fn (ClientPerson $persona): array => [
                'name' => $persona->full_name,
                'percent' => (float) $persona->ownership_percent,
                'question' => sprintf(
                    '%s detiene il %s%%: ha partecipazioni in altre imprese che operano '
                    .'sullo stesso mercato o su mercati contigui? In quel caso sono '
                    .'collegate, e i loro dati entrano al 100%%.',
                    $persona->full_name,
                    number_format((float) $persona->ownership_percent, 2, ',', '.')
                ),
            ])
            ->values()
            ->all();
    }
}
