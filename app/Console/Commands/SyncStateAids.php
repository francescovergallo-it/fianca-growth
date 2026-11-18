<?php

namespace App\Console\Commands;

use App\Models\GrantApplication;
use App\Services\Grants\StateAidLedger;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

/**
 * Riallinea il registro degli aiuti allo stato delle pratiche.
 *
 * Serve in due momenti:
 *
 * - **una volta**, su un database dove le pratiche sono state concesse prima
 *   che la registrazione automatica esistesse: quelle non hanno consumato il
 *   plafond, e la capienza mostrata è più alta del vero;
 * - **dopo una modifica dell'importo concesso** fatta senza passare da una
 *   transizione di stato, che è il caso in cui il riallineamento automatico
 *   non scatta.
 *
 * Idempotente: una riga per pratica, aggiornata.
 */
#[Signature('fianca:sync-state-aids {--client= : Solo una azienda, per id} {--apply : Scrive davvero}')]
#[Description('Allinea il registro degli aiuti de minimis allo stato delle pratiche')]
class SyncStateAids extends Command
{
    public function handle(StateAidLedger $ledger): int
    {
        $pratiche = GrantApplication::query()
            ->with(['program:id,name,funding_entity,aid_scheme,de_minimis_sector', 'client:id,company_name'])
            ->when(
                $this->option('client') !== null,
                fn ($query) => $query->where('client_id', (int) $this->option('client'))
            )
            ->orderBy('client_id')
            ->get();

        if ($pratiche->isEmpty()) {
            $this->line('Nessuna pratica da esaminare.');

            return self::SUCCESS;
        }

        if (! $this->option('apply')) {
            return $this->mostraPiano($pratiche, $ledger);
        }

        $registrate = 0;
        $ritirate = 0;
        $errori = [];

        foreach ($pratiche as $pratica) {
            try {
                $aiuto = $ledger->syncFromApplication($pratica);

                $aiuto === null ? $ritirate++ : $registrate++;
            } catch (Throwable $exception) {
                $errori[] = [$pratica->code, mb_substr($exception->getMessage(), 0, 70)];
            }
        }

        $this->info(sprintf('%d aiuti registrati o aggiornati.', $registrate));
        $this->line(sprintf('%d pratiche senza aiuto in registro (non concesse, non in de minimis, o senza importo).', $ritirate));

        if ($errori !== []) {
            $this->error(sprintf('%d non riuscite:', count($errori)));
            $this->table(['Pratica', 'Motivo'], $errori);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, GrantApplication>  $pratiche
     */
    private function mostraPiano($pratiche, StateAidLedger $ledger): int
    {
        $righe = [];

        foreach ($pratiche as $pratica) {
            $concessa = $pratica->status->isGranted();
            $deMinimis = $pratica->program?->aid_scheme?->value === 'de_minimis';
            $importo = (float) ($pratica->granted_aid_amount ?? 0);

            $esito = match (true) {
                ! $deMinimis => 'non in de minimis: nessun aiuto',
                ! $concessa => 'non concessa: nessun aiuto',
                $importo <= 0 => 'concessa senza importo: nessun aiuto',
                default => sprintf(
                    'aiuto di %s nel settore %s',
                    number_format($importo, 2, ',', '.'),
                    $ledger->sectorFor($pratica)
                ),
            };

            $righe[] = [
                $pratica->client->company_name ?? '—',
                $pratica->code,
                $pratica->status->label(),
                $esito,
            ];
        }

        $this->line('Prova a vuoto: il registro non viene modificato.');
        $this->line('');
        $this->table(['Azienda', 'Pratica', 'Stato', 'Cosa risulterebbe'], $righe);
        $this->line('');
        $this->line('Per scrivere davvero: aggiungi --apply.');

        return self::SUCCESS;
    }
}
