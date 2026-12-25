<?php

namespace App\Services\Grants;

use App\Enums\AidScheme;
use App\Models\Client;
use App\Models\ClientStateAid;
use App\Models\GrantApplication;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Il registro degli aiuti, tenuto in automatico, e la capienza.
 *
 * Il buco che chiude
 * ------------------
 * Il plafond de minimis c'era già: massimali per settore su 36 mesi mobili,
 * verifica di capienza, avvisi all'80% e al superamento. Ma il registro si
 * **riempiva a mano**: una pratica concessa dalla piattaforma non consumava il
 * plafond. Chi guardava la scheda vedeva capienza che non c'era, e l'errore
 * emergeva dal diniego.
 *
 * Qui l'aiuto si registra alla concessione e si ritira se la concessione viene
 * meno.
 *
 * La capienza prospettica
 * -----------------------
 * La domanda vera non è «quanto ho usato» ma **«se chiedo anche questa, ci
 * sta?»**. Con un plafond da 300.000, 120.000 già usati e due domande in corso
 * da 150.000 e 90.000, concederle entrambe sfora di 60.000: è un calcolo che a
 * mano nessuno rifà ogni volta, e che sbagliato costa un diniego.
 *
 * Quello che questo servizio NON fa
 * -------------------------------
 * Non valuta il **cumulo sugli stessi costi**. Due aiuti possono insistere
 * sulle stesse spese e superare l'intensità massima pur stando ciascuno nel
 * proprio plafond: quella valutazione richiede di leggere i due provvedimenti
 * e resta in `GrantApplicationCumulation`, con una persona che decide. Un
 * numero automatico su quel punto sarebbe una risposta inventata a una domanda
 * normativa.
 */
class StateAidLedger
{
    /** Il settore assunto quando il bando non lo dichiara. */
    public const DEFAULT_SECTOR = 'general';

    public function __construct(private readonly CompanyProfileService $profile) {}

    // ------------------------------------------------------------------
    // Registrazione automatica
    // ------------------------------------------------------------------

    /**
     * Allinea il registro allo stato della pratica.
     *
     * Chiamato a ogni transizione. Tre esiti:
     *
     * - **concessa e in de minimis** → la riga esiste e vale l'importo concesso;
     * - **non più concessa** (rinuncia, non ammessa, archiviazione) → la riga
     *   si ritira: lasciarla consumerebbe plafond per un aiuto che non c'è;
     * - **non in de minimis** → nessuna riga, perché non consuma quel plafond.
     */
    public function syncFromApplication(GrantApplication $application, ?User $actor = null): ?ClientStateAid
    {
        $application->loadMissing('program:id,name,funding_entity,aid_scheme,de_minimis_sector');

        $esistente = ClientStateAid::query()
            ->where('grant_application_id', $application->id)
            ->where('source', ClientStateAid::SOURCE_APPLICATION)
            ->first();

        if (! $this->consumesDeMinimis($application)) {
            $esistente?->delete();

            return null;
        }

        $importo = (float) ($application->granted_aid_amount ?? 0);

        /*
         * Concessa senza importo: non si registra zero.
         *
         * Una riga da zero euro comparirebbe nel registro come un aiuto
         * ricevuto, e nel conteggio del plafond non cambierebbe niente: solo
         * rumore su una pagina che serve a decidere.
         */
        if ($importo <= 0) {
            $esistente?->delete();

            return null;
        }

        $dati = [
            'tenant_id' => $application->tenant_id ?? 'default',
            'client_id' => $application->client_id,
            'grant_application_id' => $application->id,
            /*
             * `authority` e' obbligatoria a database.
             *
             * Un bando senza ente indicato non deve far fallire la
             * registrazione dell'aiuto: il plafond conta piu' del nome
             * dell'ente, e un errore qui lascerebbe la capienza sbagliata.
             */
            'authority' => $application->program?->funding_entity ?: 'Ente non indicato',
            'measure_name' => $application->program->name ?? 'Misura non indicata',
            'aid_scheme' => AidScheme::DeMinimis,
            'de_minimis_sector' => $this->sectorFor($application),

            /*
             * La data di CONCESSIONE, non quella di erogazione.
             *
             * Il periodo mobile di 36 mesi si conta da qui: usare la data di
             * erogazione farebbe uscire dal periodo aiuti che invece ci sono
             * ancora dentro, e l'azienda risulterebbe capiente quando non lo è.
             *
             * [CHIEDERE] Se l'imputazione corretta fosse l'erogazione, questo
             * è il punto da cambiare. Vedi VALIDAZIONE_NORMATIVA.md.
             */
            'granted_at' => $application->granted_at
                ?? $application->updated_at
                ?? Carbon::today(),

            'amount' => $importo,
            'source' => ClientStateAid::SOURCE_APPLICATION,
            'notes' => sprintf(
                'Registrato automaticamente dalla pratica %s. Si aggiorna da sé: '
                .'le modifiche a mano verrebbero sovrascritte.',
                $application->code
            ),
            'created_by' => $actor?->id,
        ];

        if ($esistente !== null) {
            $esistente->update($dati);

            return $esistente->refresh();
        }

        return ClientStateAid::query()->create($dati);
    }

    /**
     * La pratica consuma il plafond de minimis?
     *
     * Due condizioni: lo stato dice che l'ente ha concesso, e il bando è in de
     * minimis. Un bando in esenzione non consuma quel plafond, e registrarlo là
     * farebbe risultare esaurita una capienza che è intatta.
     */
    private function consumesDeMinimis(GrantApplication $application): bool
    {
        if (! $application->status->isGranted()) {
            return false;
        }

        return $application->program?->aid_scheme === AidScheme::DeMinimis;
    }

    /**
     * Il settore del bando, o quello assunto.
     *
     * Quando il bando non lo dichiara si assume il generale, **e si dichiara**
     * nella capienza: i massimali per settore differiscono di un ordine di
     * grandezza, e un contributo agricolo scalato dal plafond generale farebbe
     * risultare capiente un'azienda che non lo è.
     */
    public function sectorFor(GrantApplication $application): string
    {
        $settore = $application->program?->de_minimis_sector;

        if (! is_string($settore) || trim($settore) === '') {
            return self::DEFAULT_SECTOR;
        }

        $settore = trim($settore);

        // Un settore non configurato nei massimali non esiste: meglio il
        // generale dichiarato che un plafond da zero euro.
        $massimali = (array) config('finanza.de_minimis.ceilings', []);

        return array_key_exists($settore, $massimali) ? $settore : self::DEFAULT_SECTOR;
    }

    // ------------------------------------------------------------------
    // La capienza
    // ------------------------------------------------------------------

    /**
     * La capienza per settore, con l'impatto di ogni misura.
     *
     * @return array<string, mixed>
     */
    public function capacity(Client $client, ?Carbon $reference = null): array
    {
        $reference ??= Carbon::today();

        $stato = $this->profile->deMinimisStatus($client, $reference);
        $mesi = (int) config('finanza.de_minimis.period_months', 36);

        $aiuti = ClientStateAid::query()
            ->where('client_id', $client->id)
            ->deMinimis()
            ->inRollingPeriod($mesi, $reference)
            ->with('application:id,code')
            ->orderByDesc('granted_at')
            ->get();

        $inCorso = $this->pending($client);

        $settori = [];

        foreach ($stato as $settore => $dati) {
            $aiutiSettore = $aiuti->where('de_minimis_sector', $settore);
            $pendentiSettore = array_values(array_filter(
                $inCorso,
                fn (array $riga): bool => $riga['sector'] === $settore
            ));

            $massimale = (float) $dati['ceiling'];
            $usato = (float) $dati['used'];
            $richiesto = array_sum(array_column($pendentiSettore, 'amount'));
            $previsto = $usato + $richiesto;

            $settori[$settore] = [
                ...$dati,

                /*
                 * La capienza prospettica: la domanda vera.
                 *
                 * «Quanto ho usato» è storia; «se concedono anche queste, ci
                 * sta?» è la decisione da prendere prima di presentare.
                 */
                'pending_amount' => round($richiesto, 2),
                'pending_count' => count($pendentiSettore),
                'projected' => round($previsto, 2),
                'projected_percent' => $massimale > 0
                    ? round($previsto / $massimale * 100, 1)
                    : 0.0,
                'projected_overflow' => $previsto > $massimale
                    ? round($previsto - $massimale, 2)
                    : 0.0,
                'projected_remaining' => $previsto > $massimale
                    ? 0.0
                    : round($massimale - $previsto, 2),

                // Quanto ogni misura pesa sul massimale: è il «quanto una
                // misura influenza l'altra» in una cifra.
                'aids' => $aiutiSettore->map(fn (ClientStateAid $aid): array => [
                    'id' => $aid->id,
                    'measure_name' => $aid->measure_name,
                    'authority' => $aid->authority,
                    'granted_at' => $aid->granted_at->toDateString(),
                    'amount' => (float) $aid->amount,
                    'share_percent' => $massimale > 0
                        ? round((float) $aid->amount / $massimale * 100, 1)
                        : 0.0,
                    'source' => $aid->source,
                    'is_automatic' => $aid->source === ClientStateAid::SOURCE_APPLICATION,
                    'application_code' => $aid->application?->code,
                    'leaves_period_on' => $aid->granted_at->copy()->addMonths($mesi)->toDateString(),
                ])->values()->all(),

                'pending' => $pendentiSettore,
            ];
        }

        return [
            'sectors' => $settori,
            'assumed_sector_count' => $this->assumedSectorCount($client),

            /*
             * Il cumulo sugli stessi costi non è qui, e va detto.
             *
             * Due aiuti possono stare ciascuno nel proprio plafond e superare
             * insieme l'intensità massima sulle stesse spese. Quella
             * valutazione richiede di leggere i provvedimenti: un numero
             * automatico sarebbe una risposta inventata a una domanda
             * normativa.
             */
            'cumulation_note' => 'Questa pagina misura il plafond de minimis. Il cumulo '
                .'sugli stessi costi è una valutazione a parte, che si registra sulla '
                .'singola pratica.',
        ];
    }

    /**
     * Le domande in corso che consumerebbero il plafond.
     *
     * Non ancora concesse, quindi non nel registro: è proprio quello che serve
     * sapere prima di presentarne un'altra.
     *
     * @return array<int, array<string, mixed>>
     */
    private function pending(Client $client): array
    {
        $pratiche = GrantApplication::query()
            ->where('client_id', $client->id)
            ->with('program:id,name,aid_scheme,de_minimis_sector')
            ->get();

        $righe = [];

        foreach ($pratiche as $pratica) {
            if ($pratica->status->isGranted() || $pratica->status->isTerminal()) {
                continue;
            }

            if ($pratica->program?->aid_scheme !== AidScheme::DeMinimis) {
                continue;
            }

            /*
             * L'importo richiesto, non quello pianificato.
             *
             * Il contributo richiesto è ciò che consumerebbe il plafond;
             * l'investimento pianificato è un numero più grande e usarlo
             * farebbe sembrare esaurita una capienza che c'è.
             */
            $importo = (float) ($pratica->requested_aid_amount ?? 0);

            if ($importo <= 0) {
                continue;
            }

            $righe[] = [
                'application_id' => $pratica->id,
                'code' => $pratica->code,
                'measure_name' => $pratica->program->name,
                'status_label' => $pratica->status->label(),
                'amount' => round($importo, 2),
                'sector' => $this->sectorFor($pratica),
            ];
        }

        return $righe;
    }

    /**
     * Quante misure hanno il settore **assunto** invece di dichiarato.
     *
     * Serve a far comparire l'avviso: un numero di capienza calcolato su
     * un'assunzione va letto sapendolo.
     */
    private function assumedSectorCount(Client $client): int
    {
        return GrantApplication::query()
            ->where('client_id', $client->id)
            ->whereHas('program', function ($query): void {
                $query->where('aid_scheme', AidScheme::DeMinimis->value)
                    ->where(function ($inner): void {
                        $inner->whereNull('de_minimis_sector')
                            ->orWhere('de_minimis_sector', '');
                    });
            })
            ->count();
    }
}
