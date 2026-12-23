<?php

namespace App\Services\Drive;

use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Project;

/**
 * La struttura dell'archivio su Drive, come **dato**.
 *
 * Non stringhe sparse nei service: un albero di cartelle è una convenzione, e
 * una convenzione scritta in dieci punti diventa dieci convenzioni diverse.
 *
 * Quattro regole, da cui discende tutto il resto
 * ----------------------------------------------
 *
 * **1. Il percorso si calcola, non si cerca.** Ogni nodo ha uno `slug` stabile
 * e il suo id di Drive salvato in `drive_folders`. Cercare una cartella per
 * nome funziona finché non esistono due cartelle con nomi simili — e poi
 * divergono senza che nessuno lo noti.
 *
 * **2. Mai lo stato nel nome di una cartella.** Niente `In istruttoria/` o
 * `Ammessa/`: quando lo stato cambia bisognerebbe *spostare* i file, e
 * spostandoli su Drive **gli id cambiano**. L'archivio si romperebbe a ogni
 * avanzamento di pratica. Si raggruppa per **natura** del documento, che non
 * cambia mai.
 *
 * **3. Quello che il cliente dà e quello che produciamo noi stanno separati.**
 * Mescolati, non si sa più quale versione del modulo è stata inoltrata.
 *
 * **4. I documenti dell'azienda vivono una volta sola.** Visura, statuto e
 * bilanci stanno sull'azienda, non dentro ogni pratica: la piattaforma riusa
 * lo stesso documento su più pratiche, e duplicarlo significherebbe avere due
 * visure di cui una scaduta. Nella pratica si mette una **scorciatoia**.
 *
 * I prefissi numerici
 * -------------------
 * Ci sono perché l'ordine alfabetico italiano è casuale rispetto al lavoro:
 * senza, «Rendicontazione» compare prima di «Visure».
 */
class DriveFolderBlueprint
{
    /** Chi possiede un nodo: serve a `drive_folders.owner_type`. */
    public const OWNER_STUDIO = 'studio';

    /*
     * Gli slug dei nodi a cui il codice si aggancia.
     *
     * Costanti e non stringhe scritte al volo: un refuso in `'client.visure'`
     * creerebbe una cartella nuova invece di trovare quella giusta, e nessuno
     * se ne accorgerebbe fino a quando non si cercano i documenti.
     */
    public const STUDIO_ROOT = 'studio.root';

    public const STUDIO_MODULISTICA = 'studio.modulistica';

    public const STUDIO_MODELLI = 'studio.modelli';

    public const STUDIO_NORMATIVA = 'studio.normativa';

    public const STUDIO_BANDI = 'studio.bandi';

    public const PROGRAM_ROOT = 'program.root';

    public const PROGRAM_AVVISO = 'program.avviso';

    public const PROGRAM_RETTIFICHE = 'program.rettifiche';

    public const PROGRAM_MODULISTICA = 'program.modulistica';

    public const CLIENTS_ROOT = 'studio.clienti';

    public const CLIENT_ROOT = 'client.root';

    public const CLIENT_VISURE = 'client.anagrafica.visure';

    public const CLIENT_SOCIETARIO = 'client.anagrafica.societario';

    public const CLIENT_ORGANIGRAMMA = 'client.anagrafica.organigramma';

    public const CLIENT_DELEGHE = 'client.anagrafica.deleghe';

    public const CLIENT_BILANCI = 'client.bilanci';

    public const CLIENT_DIMENSIONE = 'client.bilanci.dimensione';

    public const CLIENT_DURC = 'client.durc';

    public const CLIENT_METODO_4A = 'client.metodo4a';

    public const CLIENT_PRATICHE = 'client.pratiche';

    public const CLIENT_ALTRO = 'client.altro';

    public const PROJECT_ROOT = 'project.root';

    public const APPLICATION_ROOT = 'application.root';

    public const APPLICATION_DOMANDA = 'application.domanda';

    public const APPLICATION_SPESE = 'application.spese';

    public const APPLICATION_DOMANDA_RICEVUTO = 'application.domanda.ricevuto';

    public const APPLICATION_DOMANDA_PRODOTTO = 'application.domanda.prodotto';

    public const APPLICATION_CONCESSIONE = 'application.concessione';

    public const APPLICATION_PREVENTIVI = 'application.spese.preventivi';

    public const APPLICATION_FATTURE = 'application.spese.fatture';

    public const APPLICATION_QUIETANZE = 'application.spese.quietanze';

    public const APPLICATION_SAL = 'application.rendicontazione.sal';

    public const APPLICATION_FINALE = 'application.rendicontazione.finale';

    public const APPLICATION_COMUNICAZIONI = 'application.comunicazioni';

    /**
     * Il ramo dello studio: materiale che non appartiene a un cliente.
     *
     * `Modulistica per misura` è lo spazio dove si caricano i moduli ufficiali
     * di ogni bando: è l'ingresso da cui, in una fase successiva, si
     * produrranno i moduli compilati per il singolo cliente.
     *
     * @return array<string, array{name: string|null, parent: string|null}> `name` nullo sulla radice:
     *                                                                      lo porta l'entita' (azienda, commessa, pratica)
     */
    public function studio(): array
    {
        return [
            self::STUDIO_ROOT => ['name' => '00 Studio', 'parent' => null],
            self::STUDIO_MODULISTICA => ['name' => 'Modulistica per misura', 'parent' => self::STUDIO_ROOT],
            self::STUDIO_BANDI => ['name' => 'Bandi', 'parent' => self::STUDIO_ROOT],
            self::STUDIO_MODELLI => ['name' => 'Modelli documenti', 'parent' => self::STUDIO_ROOT],
            self::STUDIO_NORMATIVA => ['name' => 'Normativa e circolari', 'parent' => self::STUDIO_ROOT],

            // Le aziende sotto un unico ramo: con cinquanta clienti la radice
            // del Drive diventa illeggibile.
            self::CLIENTS_ROOT => ['name' => 'Clienti', 'parent' => null],
        ];
    }

    /**
     * L'anno sotto «Bandi»: nasce con il primo bando di quell'anno.
     *
     * @return array<string, array{name: string, parent: string}>
     */
    public function programYear(int $year): array
    {
        return [$this->programYearNode($year) => ['name' => (string) $year, 'parent' => self::STUDIO_BANDI]];
    }

    private function programYearNode(int $year): string
    {
        return self::STUDIO_BANDI.'.'.$year;
    }

    /**
     * Il ramo di un bando.
     *
     * @return array<string, array{name: string|null, parent: string|null}>
     */
    public function program(int $year): array
    {
        return [
            self::PROGRAM_ROOT => ['name' => null, 'parent' => $this->programYearNode($year)],
            self::PROGRAM_AVVISO => ['name' => 'Avviso e allegati', 'parent' => self::PROGRAM_ROOT],
            self::PROGRAM_RETTIFICHE => ['name' => 'Rettifiche e FAQ', 'parent' => self::PROGRAM_ROOT],
            self::PROGRAM_MODULISTICA => ['name' => 'Modulistica', 'parent' => self::PROGRAM_ROOT],
        ];
    }

    /**
     * Il ramo di un'azienda.
     *
     * `04 Metodo 4A` e `05 Pratiche` sono contenitori: i rami dentro nascono
     * quando nasce la commessa o la pratica, non prima. Creare in anticipo
     * cartelle vuote per cose che potrebbero non esistere mai rende il Drive
     * illeggibile, ed è il motivo per cui si smette di usarlo.
     *
     * @return array<string, array{name: string|null, parent: string|null}> `name` nullo sulla radice:
     *                                                                      lo porta l'entita' (azienda, commessa, pratica)
     */
    public function client(): array
    {
        $anagrafica = 'client.anagrafica';

        return [
            self::CLIENT_ROOT => ['name' => null, 'parent' => self::CLIENTS_ROOT],

            $anagrafica => ['name' => '01 Anagrafica e societario', 'parent' => self::CLIENT_ROOT],
            self::CLIENT_VISURE => ['name' => 'Visure', 'parent' => $anagrafica],
            self::CLIENT_SOCIETARIO => ['name' => 'Atto costitutivo e statuto', 'parent' => $anagrafica],
            self::CLIENT_ORGANIGRAMMA => ['name' => 'Organigramma e processi', 'parent' => $anagrafica],
            self::CLIENT_DELEGHE => ['name' => 'Deleghe e procure', 'parent' => $anagrafica],

            self::CLIENT_BILANCI => ['name' => '02 Bilanci e fiscale', 'parent' => self::CLIENT_ROOT],
            self::CLIENT_DIMENSIONE => ['name' => 'Dimensione d\'impresa', 'parent' => self::CLIENT_BILANCI],

            self::CLIENT_DURC => ['name' => '03 DURC e certificazioni', 'parent' => self::CLIENT_ROOT],
            self::CLIENT_METODO_4A => ['name' => '04 Metodo 4A', 'parent' => self::CLIENT_ROOT],
            self::CLIENT_PRATICHE => ['name' => '05 Pratiche', 'parent' => self::CLIENT_ROOT],
            self::CLIENT_ALTRO => ['name' => '99 Altro', 'parent' => self::CLIENT_ROOT],
        ];
    }

    /**
     * Il ramo di una commessa del Metodo 4A: le quattro A.
     *
     * Qui le fasi **sono** la natura del documento, non uno stato: un verbale
     * dell'Ascolto resta un documento dell'Ascolto anche quando la commessa è
     * in Assistenza.
     *
     * @return array<string, array{name: string|null, parent: string|null}> `name` nullo sulla radice:
     *                                                                      lo porta l'entita' (azienda, commessa, pratica)
     */
    public function project(): array
    {
        $nodi = [
            self::PROJECT_ROOT => ['name' => null, 'parent' => self::CLIENT_METODO_4A],
        ];

        foreach (['Ascolto', 'Analisi', 'Azioni', 'Assistenza'] as $indice => $fase) {
            $nodi['project.fase.'.mb_strtolower($fase)] = [
                'name' => ($indice + 1).' '.$fase,
                'parent' => self::PROJECT_ROOT,
            ];
        }

        return $nodi;
    }

    /**
     * Il ramo di una pratica di finanza agevolata.
     *
     * L'ordine segue il ciclo di vita, ma i nomi descrivono **cosa contiene**
     * la cartella, non a che punto è la pratica: lo stato sta in FIANCA, dove
     * cambiare non costa niente.
     *
     * @return array<string, array{name: string|null, parent: string|null}> `name` nullo sulla radice:
     *                                                                      lo porta l'entita' (azienda, commessa, pratica)
     */
    public function application(): array
    {
        $domanda = self::APPLICATION_DOMANDA;
        $spese = self::APPLICATION_SPESE;
        $rendicontazione = 'application.rendicontazione';

        return [
            self::APPLICATION_ROOT => ['name' => null, 'parent' => self::CLIENT_PRATICHE],

            $domanda => ['name' => '1 Domanda', 'parent' => self::APPLICATION_ROOT],
            self::APPLICATION_DOMANDA_RICEVUTO => ['name' => 'Ricevuto dal cliente', 'parent' => $domanda],

            /*
             * Separata di proposito: qui finiscono i moduli compilati dalla
             * piattaforma, pronti da inoltrare. Nella stessa cartella dei
             * documenti ricevuti non si saprebbe più quale versione è stata
             * mandata all'ente.
             */
            self::APPLICATION_DOMANDA_PRODOTTO => ['name' => 'Prodotto da FIANCA', 'parent' => $domanda],

            self::APPLICATION_CONCESSIONE => ['name' => '2 Concessione', 'parent' => self::APPLICATION_ROOT],

            $spese => ['name' => '3 Spese', 'parent' => self::APPLICATION_ROOT],
            self::APPLICATION_PREVENTIVI => ['name' => 'Preventivi', 'parent' => $spese],
            self::APPLICATION_FATTURE => ['name' => 'Fatture', 'parent' => $spese],
            self::APPLICATION_QUIETANZE => ['name' => 'Quietanze e pagamenti', 'parent' => $spese],

            $rendicontazione => ['name' => '4 Rendicontazione', 'parent' => self::APPLICATION_ROOT],
            self::APPLICATION_SAL => ['name' => 'SAL', 'parent' => $rendicontazione],
            self::APPLICATION_FINALE => ['name' => 'Finale', 'parent' => $rendicontazione],

            self::APPLICATION_COMUNICAZIONI => ['name' => '5 Comunicazioni e varianti', 'parent' => self::APPLICATION_ROOT],
        ];
    }

    /**
     * Il nome della cartella di un'azienda.
     *
     * Porta la **partita IVA** e non l'id interno: la ragione sociale si
     * scrive in dieci modi e può cambiare, la partita IVA no. Chi guarda il
     * Drive senza FIANCA deve poter riconoscere l'azienda, e un `#47` non
     * glielo dice.
     *
     * Rinominarla a mano su Drive non rompe niente: si conserva l'id.
     */
    public function clientFolderName(Client $client): string
    {
        $nome = trim((string) $client->company_name) !== ''
            ? trim((string) $client->company_name)
            : 'Azienda #'.$client->id;

        $partitaIva = preg_replace('/\D+/', '', (string) $client->vat_number) ?? '';

        return $this->sanitize(
            $partitaIva !== '' ? $nome.' — '.$partitaIva : $nome.' — #'.$client->id
        );
    }

    /**
     * Il nome della cartella di un bando, con l'edizione se non c'è già.
     */
    public function programFolderName(GrantProgram $program): string
    {
        $nome = trim((string) $program->name) ?: 'Bando #'.$program->id;
        $edizione = trim((string) $program->edition);

        return $this->sanitize(
            $edizione !== '' && ! str_contains($nome, $edizione) ? $nome.' — '.$edizione : $nome
        );
    }

    /**
     * L'anno di apertura, o quello di messa a catalogo se non si conosce.
     */
    public function programYearOf(GrantProgram $program): int
    {
        return (int) ($program->window_opens_at ?? $program->created_at ?? now())->format('Y');
    }

    public function projectFolderName(Project $project): string
    {
        $nome = trim((string) $project->name);

        return $this->sanitize($nome !== '' ? $nome : 'Commessa #'.$project->id);
    }

    /**
     * Il nome della cartella di una pratica: codice più bando.
     *
     * Il codice viene prima perché è l'unico elemento univoco e stabile, e
     * perché è quello che si cerca: in un elenco di venti pratiche si scorre
     * per codice, non per nome del bando.
     */
    public function applicationFolderName(GrantApplication $application): string
    {
        $codice = trim((string) $application->code) !== ''
            ? trim((string) $application->code)
            : 'PRA-'.$application->id;

        $bando = trim((string) ($application->program->name ?? ''));

        return $this->sanitize($bando !== '' ? $codice.' — '.$bando : $codice);
    }

    /**
     * Ripulisce un nome di cartella.
     *
     * Drive accetta quasi tutto, ma `/` dentro un nome rende il percorso
     * ambiguo per chiunque lo legga, e un nome di 300 caratteri rende
     * illeggibile l'elenco.
     */
    private function sanitize(string $name): string
    {
        $name = (string) preg_replace('#[/\\\\]+#', '-', $name);
        $name = trim((string) preg_replace('/\s+/', ' ', $name));

        return mb_substr($name, 0, 120);
    }
}
