<?php

namespace App\Console\Commands;

use App\Services\Drive\GoogleDriveAudit;
use App\Services\Drive\GoogleDriveContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Verifica l'accesso a Google Drive e i riferimenti salvati a database.
 *
 * Va eseguito **due volte** nel passaggio al Drive condiviso:
 *
 * 1. **prima** di spostare i file, per avere la fotografia di quanti
 *    riferimenti ci sono e dove puntano;
 * 2. **dopo**, perché spostando i file su Google **gli id cambiano**: le
 *    colonne a database continuano a contenere quelli vecchi.
 *
 * Senza, l'errore si manifesterebbe un cliente alla volta, mesi dopo, come
 * «l'archivio di quell'azienda non si apre» — indistinguibile da un problema
 * di permessi.
 */
#[Signature('fianca:drive-check {--full : Verifica ogni riferimento contro Drive, non solo l\'accesso} {--limit=0 : Quanti riferimenti mostrare al massimo (0 = tutti)}')]
#[Description('Verifica l\'accesso a Google Drive e segnala i riferimenti salvati che non sono piu\' raggiungibili')]
class DriveCheck extends Command
{
    public function handle(GoogleDriveContext $context, GoogleDriveAudit $audit): int
    {
        $this->modalita($context);

        $accesso = $audit->testAccess();

        if (! $accesso['ok']) {
            $this->error($accesso['message']);
            $this->linea();

            /*
             * Il consiglio sulla condivisione si dà solo se il problema può
             * essere quello.
             *
             * Stampato sotto «l'API non è abilitata» direbbe due cose in
             * contrasto, e si darebbe retta a quella sbagliata: la
             * condivisione è già giusta, manca l'accensione del servizio.
             */
            if (! str_contains($accesso['message'], 'non è abilitata')) {
                $this->warn(
                    'Se il Drive condiviso esiste, va aggiunto il service account come '
                    .'membro: in Google Drive aprilo, «Gestisci membri», aggiungi '
                    .'l\'indirizzo del service account con ruolo Gestore o Autore di '
                    .'contenuti. Senza, ogni file risponde «non trovato» e sembra tutto rotto.'
                );
            }

            return self::FAILURE;
        }

        $this->info($accesso['message']);

        $riferimenti = $audit->references();

        if ($riferimenti === []) {
            $this->linea();
            $this->line('Nessun riferimento a Drive salvato a database.');

            return self::SUCCESS;
        }

        $this->riepilogo($riferimenti);

        if (! $this->option('full')) {
            $this->linea();
            $this->line(sprintf(
                'Verifica dei singoli riferimenti non eseguita: aggiungi --full. '
                .'Sono %d id distinti, quindi altrettante chiamate a Google.',
                count(array_unique(array_column($riferimenti, 'drive_id')))
            ));

            return self::SUCCESS;
        }

        return $this->verificaCompleta($audit, $context);
    }

    private function modalita(GoogleDriveContext $context): void
    {
        $info = $context->describe();

        $this->line('Modalità: '.($info['mode'] === 'shared_drive'
            ? 'Drive condiviso ('.$info['shared_drive_id'].')'
            : 'Drive personale'));

        if ($info['impersonating']) {
            /*
             * L'impersonazione va detta ogni volta.
             *
             * Finché è attiva, i documenti dei clienti stanno nel Drive
             * personale di una persona: il giorno in cui quell'account cambia,
             * la piattaforma li perde tutti. Non è un dettaglio di
             * configurazione, è il rischio che questo comando esiste per
             * chiudere.
             */
            $this->warn('Impersonazione attiva su '.$info['impersonated_user'].': i file '
                .'stanno nel Drive personale di quell\'account.');
        }

        $this->linea();
    }

    /**
     * @param  array<int, array<string, mixed>>  $riferimenti
     */
    private function riepilogo(array $riferimenti): void
    {
        $perGruppo = [];

        foreach ($riferimenti as $riferimento) {
            $chiave = $riferimento['label'].' · '.$riferimento['column'];
            $perGruppo[$chiave] = ($perGruppo[$chiave] ?? 0) + 1;
        }

        ksort($perGruppo);

        $this->table(
            ['Dove', 'Riferimenti'],
            array_map(
                fn (string $k, int $v): array => [$k, (string) $v],
                array_keys($perGruppo),
                array_values($perGruppo)
            )
        );

        $this->line(sprintf(
            'Totale: %d riferimenti, %d id distinti.',
            count($riferimenti),
            count(array_unique(array_column($riferimenti, 'drive_id')))
        ));
    }

    private function verificaCompleta(GoogleDriveAudit $audit, GoogleDriveContext $context): int
    {
        $this->linea();
        $this->line('Verifica in corso. Una chiamata per id distinto.');

        $verificati = 0;

        try {
            $rotti = $audit->findBroken(function () use (&$verificati): void {
                $verificati++;

                if ($verificati % 25 === 0) {
                    $this->line('  …'.$verificati.' verificati');
                }
            });
        } catch (Throwable $exception) {
            $this->error('Verifica interrotta: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->linea();

        if ($rotti === []) {
            $this->info(sprintf(
                'Tutti i %d id sono raggiungibili%s.',
                $verificati,
                $context->usesSharedDrive() ? ' e dentro il Drive condiviso' : ''
            ));

            return self::SUCCESS;
        }

        $limite = (int) $this->option('limit');
        $mostrati = $limite > 0 ? array_slice($rotti, 0, $limite) : $rotti;

        $this->error(sprintf('%d riferimenti NON raggiungibili:', count($rotti)));

        $this->table(
            ['Dove', 'Record', 'Colonna', 'Id Drive', 'Motivo'],
            array_map(fn (array $r): array => [
                $r['label'],
                mb_substr((string) $r['name'], 0, 40),
                $r['column'],
                mb_substr((string) $r['drive_id'], 0, 20).'…',
                mb_substr((string) $r['reason'], 0, 60),
            ], $mostrati)
        );

        if ($limite > 0 && count($rotti) > $limite) {
            $this->line(sprintf('(mostrati %d di %d: togli --limit per vederli tutti)', $limite, count($rotti)));
        }

        $this->linea();
        $this->warn(
            'Questi riferimenti vanno riassegnati a mano dalla scheda del record: '
            .'il comando non li corregge da sé, perché indovinare quale file su Drive '
            .'corrisponda a quale pratica è esattamente il tipo di errore che nessuno '
            .'verificherebbe.'
        );

        // Esce 1: così uno script di rilascio si ferma invece di proseguire su
        // un archivio a metà.
        return self::FAILURE;
    }

    private function linea(): void
    {
        $this->line('');
    }
}
