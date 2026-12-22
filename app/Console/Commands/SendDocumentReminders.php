<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPerTenant;
use App\Models\DocumentRequest;
use App\Services\Documents\DocumentRequestService;
use App\Services\Notifications\ClientNotifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Sollecita i documenti chiesti e non arrivati.
 *
 * Divisione del lavoro con il motore degli avvisi, perché qui si rischiano
 * due meccanismi che fanno la stessa cosa: **il motore rende visibile** una
 * richiesta scaduta, **questo comando sollecita** — cioè decide che è il
 * momento di richiamare, e lo scrive nel registro.
 *
 * L'intervallo minimo fra due solleciti non è una gentilezza: un sollecito al
 * giorno non fa arrivare il documento prima, fa spostare il mittente nella
 * cartella che non si legge — e a quel punto non arrivano più nemmeno le
 * comunicazioni che contano.
 *
 * Il sollecito si registra **dopo** che la notifica è stata creata. Segnarlo
 * prima vorrebbe dire scrivere nel registro che il cliente è stato avvisato
 * quando non lo è stato, ed è esattamente il registro che si vuole poter
 * mostrare quando qualcuno dice «non me l'avete mai chiesto».
 */
#[Signature('fianca:send-document-reminders {--dry-run : Mostra chi verrebbe sollecitato senza scrivere nulla}')]
#[Description('Sollecita i documenti richiesti e non ancora arrivati')]
class SendDocumentReminders extends Command
{
    use RunsPerTenant;

    public function handle(DocumentRequestService $requests, ClientNotifier $notifier): int
    {
        return $this->eachTenant(fn (): int => $this->perStudio($requests, $notifier));
    }

    private function perStudio(DocumentRequestService $requests, ClientNotifier $notifier): int
    {
        $daSollecitare = $requests->dueForReminder();

        if ($daSollecitare->isEmpty()) {
            $this->line('Nessun documento da sollecitare.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->table(
                ['Azienda', 'Documento', 'Scaduto il', 'Solleciti'],
                $daSollecitare->map(fn (DocumentRequest $r): array => [
                    $r->client->company_name ?? '—',
                    $r->title,
                    $r->due_at?->format('d/m/Y') ?? '—',
                    (string) $r->reminder_count,
                ])->all()
            );

            $this->line('');
            $this->line('Prova a vuoto: nessun sollecito registrato.');

            return self::SUCCESS;
        }

        $inviati = 0;

        foreach ($daSollecitare as $richiesta) {
            /*
             * La notifica arriva al cliente dal digest giornaliero, non da
             * qui: una email per ogni sollecito romperebbe la regola «una
             * sola email al giorno», che è quella che tiene il mittente fuori
             * dallo spam.
             */
            $notifier->syncFromAlerts((int) $richiesta->client_id);
            $notifier->documentReminder($richiesta);

            $requests->recordReminder($richiesta);
            $inviati++;
        }

        $this->info(sprintf('%d solleciti registrati.', $inviati));

        return self::SUCCESS;
    }
}
