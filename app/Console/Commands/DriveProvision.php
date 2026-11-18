<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\Project;
use App\Services\Drive\DriveFolderProvisioner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Crea l'archivio su Drive secondo la struttura di `DriveFolderBlueprint`.
 *
 * **Non scrive per default.** Senza `--apply` mostra l'elenco esatto delle
 * cartelle che verrebbero create e non tocca niente: è l'unico comando della
 * piattaforma che scrive su un servizio esterno su cui non si torna indietro
 * con un `down()`, e una struttura sbagliata si corregge a mano cartella per
 * cartella.
 *
 * La prova a vuoto funziona **anche senza accesso a Drive**, perché la
 * struttura è un dato: si può leggere prima di aver aggiunto il service
 * account al Drive condiviso.
 */
#[Signature('fianca:drive-provision
    {--client= : Id o partita IVA di una sola azienda}
    {--project= : Id di una commessa}
    {--application= : Id di una pratica}
    {--all-clients : Tutte le aziende (solo con --apply, e dopo averne provata una)}
    {--apply : Crea davvero le cartelle}')]
#[Description('Crea su Drive la struttura di cartelle dell\'archivio. Senza --apply mostra solo cosa farebbe')]
class DriveProvision extends Command
{
    public function handle(DriveFolderProvisioner $provisioner): int
    {
        $client = $this->resolveClient();

        if ($client === false) {
            return self::FAILURE;
        }

        $project = $this->resolveProject();
        $application = $this->resolveApplication();

        if ($project === false || $application === false) {
            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            return $this->mostraPiano($provisioner, $client, $project, $application);
        }

        $problema = $provisioner->readinessProblem();

        if ($problema !== null) {
            $this->error($problema);

            return self::FAILURE;
        }

        return $this->crea($provisioner, $client, $project, $application);
    }

    // ------------------------------------------------------------------
    // Prova a vuoto
    // ------------------------------------------------------------------

    private function mostraPiano(
        DriveFolderProvisioner $provisioner,
        ?Client $client,
        ?Project $project,
        ?GrantApplication $application,
    ): int {
        $piano = $provisioner->plan($client, $project, $application);

        $this->line('Prova a vuoto: nessuna cartella viene creata.');
        $this->line('');

        $this->table(
            ['Percorso', 'Stato'],
            array_map(fn (array $riga): array => [
                $riga['path'],
                $riga['exists'] ? 'già registrata' : 'da creare',
            ], $piano)
        );

        $daCreare = count(array_filter($piano, fn (array $r): bool => ! $r['exists']));

        $this->line(sprintf(
            '%d nodi in totale, %d da creare.',
            count($piano),
            $daCreare
        ));

        if ($client === null && ! $this->option('all-clients')) {
            $this->line('');
            $this->line('Aggiungi --client=<id o partita IVA> per vedere anche il ramo di un\'azienda.');
        }

        $problema = $provisioner->readinessProblem();

        if ($problema !== null) {
            $this->line('');
            $this->warn('Per creare davvero: '.$problema);
        } else {
            $this->line('');
            $this->line('Per creare davvero: aggiungi --apply.');
        }

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------
    // Creazione
    // ------------------------------------------------------------------

    private function crea(
        DriveFolderProvisioner $provisioner,
        ?Client $client,
        ?Project $project,
        ?GrantApplication $application,
    ): int {
        try {
            $studio = $provisioner->ensureStudio();
            $this->info(sprintf('Struttura dello studio: %d nodi.', count($studio)));

            if ($client !== null) {
                $cartelle = $provisioner->ensureForClient($client);
                $this->info(sprintf(
                    '%s: %d nodi.',
                    $client->company_name,
                    count($cartelle)
                ));
            }

            if ($project !== null) {
                $cartelle = $provisioner->ensureForProject($project);
                $this->info(sprintf('Commessa «%s»: %d nodi.', $project->name, count($cartelle)));
            }

            if ($application !== null) {
                $cartelle = $provisioner->ensureForApplication($application);
                $this->info(sprintf('Pratica «%s»: %d nodi.', $application->code, count($cartelle)));
            }

            if ($this->option('all-clients')) {
                return $this->creaPerTutti($provisioner);
            }
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line('');
        $this->line('Rieseguibile: i nodi già registrati vengono riusati, non duplicati.');

        return self::SUCCESS;
    }

    private function creaPerTutti(DriveFolderProvisioner $provisioner): int
    {
        $clienti = Client::query()->orderBy('company_name')->get();

        $this->line('');
        $this->line(sprintf('%d aziende da predisporre.', $clienti->count()));

        $fatte = 0;
        $errori = [];

        foreach ($clienti as $azienda) {
            try {
                $provisioner->ensureForClient($azienda);
                $fatte++;
            } catch (Throwable $exception) {
                /*
                 * Un'azienda che fallisce non ferma le altre: su cinquanta
                 * clienti, interrompere al primo problema lascerebbe
                 * l'archivio a metà e costringerebbe a capire dove si era
                 * arrivati.
                 */
                $errori[] = [$azienda->company_name, mb_substr($exception->getMessage(), 0, 80)];
            }
        }

        $this->info(sprintf('%d aziende predisposte.', $fatte));

        if ($errori !== []) {
            $this->error(sprintf('%d non riuscite:', count($errori)));
            $this->table(['Azienda', 'Motivo'], $errori);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------
    // Risoluzione degli argomenti
    // ------------------------------------------------------------------

    /**
     * @return Client|null|false false se l'argomento non si risolve
     */
    private function resolveClient(): Client|null|false
    {
        $valore = $this->option('client');

        if ($valore === null || trim((string) $valore) === '') {
            return null;
        }

        $valore = trim((string) $valore);

        $client = ctype_digit($valore)
            ? Client::query()->find((int) $valore)
            : null;

        if ($client === null) {
            // Per partita IVA: si confrontano le sole cifre, perché a
            // database può essere salvata con o senza il prefisso IT.
            $cifre = preg_replace('/\D+/', '', $valore) ?? '';

            if ($cifre !== '') {
                $client = Client::query()->get(['id', 'vat_number'])
                    ->first(fn (Client $c): bool => preg_replace('/\D+/', '', (string) $c->vat_number) === $cifre);

                $client = $client !== null ? Client::query()->find($client->id) : null;
            }
        }

        if ($client === null) {
            $this->error('Nessuna azienda trovata per «'.$valore.'».');

            return false;
        }

        return $client;
    }

    private function resolveProject(): Project|null|false
    {
        $valore = $this->option('project');

        if ($valore === null || trim((string) $valore) === '') {
            return null;
        }

        $project = Project::query()->with('client')->find((int) $valore);

        if ($project === null) {
            $this->error('Nessuna commessa con id '.$valore.'.');

            return false;
        }

        return $project;
    }

    private function resolveApplication(): GrantApplication|null|false
    {
        $valore = $this->option('application');

        if ($valore === null || trim((string) $valore) === '') {
            return null;
        }

        $application = GrantApplication::query()
            ->with(['client', 'program:id,name'])
            ->find((int) $valore);

        if ($application === null) {
            $this->error('Nessuna pratica con id '.$valore.'.');

            return false;
        }

        return $application;
    }
}
