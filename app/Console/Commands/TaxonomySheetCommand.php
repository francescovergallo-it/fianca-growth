<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Grants\TaxonomySheet;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Il censimento delle spese su foglio: esporta, importa, e prova prima.
 *
 * Esiste come comando e non solo come pulsante perché il primo censimento è
 * un giro di prova e correzione: si esporta, si compila, si prova l'import,
 * si corregge il foglio. Farlo dall'interfaccia a ogni giro, su un file da
 * centinaia di righe, sarebbe lento abbastanza da non farlo.
 */
class TaxonomySheetCommand extends Command
{
    protected $signature = 'fianca:taxonomy-sheet
        {action : export | import | check}
        {--file= : percorso del file xlsx}
        {--program= : id del bando, per esportare la sola ammissibilita di quel bando}';

    protected $description = 'Esporta o importa il censimento delle spese (tassonomia e ammissibilita).';

    public function handle(TaxonomySheet $sheet): int
    {
        $azione = (string) $this->argument('action');

        $file = (string) ($this->option('file') ?: match ($azione) {
            'export' => storage_path('app/private/censimento-spese.xlsx'),
            default => '',
        });

        try {
            return match ($azione) {
                'export' => $this->esporta($sheet, $file),

                /*
                 * `check` è l'import a vuoto.
                 *
                 * Conta che cosa entrerebbe e che cosa verrebbe scartato,
                 * senza scrivere niente. Su un censimento di centinaia di
                 * righe compilato a mano, scoprire i problemi DOPO averli
                 * scritti significa correggerli nel database invece che nel
                 * foglio - e il foglio resta la fonte.
                 */
                'check' => $this->importa($sheet, $file, true),
                'import' => $this->importa($sheet, $file, false),

                default => $this->azioneSconosciuta($azione),
            };
        } catch (RuntimeException $errore) {
            $this->error($errore->getMessage());

            return self::FAILURE;
        }
    }

    private function esporta(TaxonomySheet $sheet, string $file): int
    {
        $programma = $this->option('program');

        $percorso = $sheet->export($file, $programma === null ? null : (int) $programma);

        $this->info('Foglio del censimento scritto in:');
        $this->line('    '.$percorso);
        $this->newLine();
        $this->line('Il codice e\' la chiave: reimportando lo stesso foglio le righe si');
        $this->line('aggiornano invece di duplicarsi. Le colonne si leggono per intestazione,');
        $this->line('quindi si possono spostare e se ne possono aggiungere.');

        return self::SUCCESS;
    }

    private function importa(TaxonomySheet $sheet, string $file, bool $prova): int
    {
        if ($file === '') {
            $this->error('Serve il file da leggere: --file=percorso.xlsx');

            return self::FAILURE;
        }

        /*
         * Nessun attore da riga di comando, di proposito.
         *
         * Un attore inventato sarebbe peggio di nessuno: una riga che dice
         * «importato da Mario» quando Mario non c'era e' una traccia falsa, e
         * le tracce si leggono quando qualcosa e' andato storto.
         */
        $esito = $sheet->import($file, null, $prova);

        $this->line($prova ? 'PROVA A VUOTO: non e\' stato scritto niente.' : 'Import eseguito.');
        $this->newLine();

        $problemi = 0;

        foreach (['taxonomy' => 'Tassonomia', 'eligibility' => 'Ammissibilita'] as $chiave => $etichetta) {
            $blocco = $esito[$chiave];

            $this->line(sprintf(
                '%s: %d create, %d aggiornate, %d scartate',
                $etichetta,
                $blocco['created'],
                $blocco['updated'],
                $blocco['skipped']
            ));

            /*
             * I problemi si stampano tutti, non i primi tre.
             *
             * Sono le righe su cui c'era qualcosa da guardare: troncarle
             * nasconde esattamente quello che serve per correggere il foglio.
             */
            foreach ($blocco['problems'] as $problema) {
                $this->warn('    '.$problema);
                $problemi++;
            }
        }

        $this->newLine();

        if ($problemi > 0) {
            $this->warn(sprintf('%d righe da sistemare nel foglio.', $problemi));
        }

        $this->line('Quello che entra resta «da validare»: il foglio dice cosa, non dice');
        $this->line('«verificato su fonte». La validazione e\' un atto separato.');

        return self::SUCCESS;
    }

    private function azioneSconosciuta(string $azione): int
    {
        $this->error(sprintf('Azione «%s» non riconosciuta: usa export, import o check.', $azione));

        return self::FAILURE;
    }

}
