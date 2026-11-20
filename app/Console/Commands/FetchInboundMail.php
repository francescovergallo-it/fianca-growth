<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPerTenant;
use App\Services\Messaging\InboundMailImporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Porta dentro le email dei clienti, come messaggi nei fili.
 *
 * Finché la sorgente non è collegata **non fallisce**: dice che manca e si
 * ferma. Un comando schedulato che va in errore ogni notte per
 * un'integrazione non ancora attiva insegna a ignorare gli errori di quel
 * comando, e il giorno in cui fallisce per un motivo vero nessuno guarda.
 *
 * Le email con un mittente non riconosciuto **restano in casella** e vengono
 * elencate: segnarle lavorate le farebbe sparire da entrambe le parti, e il
 * cliente resterebbe convinto di aver scritto.
 */
#[Signature('fianca:fetch-inbound-mail {--limit=50 : Quante email al massimo}')]
#[Description('Importa le email dei clienti come messaggi nelle conversazioni')]
class FetchInboundMail extends Command
{
    use RunsPerTenant;

    public function handle(InboundMailImporter $importer): int
    {
        return $this->eachTenant(fn (): int => $this->perStudio($importer));
    }

    private function perStudio(InboundMailImporter $importer): int
    {
        $esito = $importer->import((int) $this->option('limit'));

        if ($esito['configured'] === false) {
            $this->warn('Nessuna sorgente di posta collegata: le email non entrano in piattaforma.');
            $this->line('Serve la decisione su come arrivano (casella IMAP dedicata, oppure');
            $this->line('inoltro a un indirizzo della piattaforma): vedi docs/CONVERSAZIONI.md.');

            return self::SUCCESS;
        }

        $this->info(sprintf('%d email importate.', $esito['imported']));

        if ($esito['skipped'] !== []) {
            $this->warn(sprintf('%d non importate, e restano in casella:', count($esito['skipped'])));

            $this->table(
                ['Da', 'Oggetto', 'Motivo'],
                array_map(
                    fn (array $riga): array => [$riga['from'], $riga['subject'], $riga['reason']],
                    $esito['skipped']
                )
            );
        }

        return self::SUCCESS;
    }
}
