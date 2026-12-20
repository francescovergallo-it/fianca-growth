<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPerTenant;
use App\Enums\UserRole;
use App\Mail\ClientDigestMail;
use App\Models\ClientNotification;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Riepilogo giornaliero per gli utenti cliente.
 *
 * Una sola email al giorno, per scelta del committente: le notifiche vivono in
 * piattaforma, l'email serve a far tornare il cliente.
 *
 * Due comportamenti che tengono credibile il mittente.
 *
 * **Chi non ha niente non riceve niente.** Una mail «nessun aggiornamento»
 * ogni mattina insegna a ignorare il mittente proprio nei giorni in cui conta.
 *
 * **Una notifica entra in un riepilogo sola volta.** `digested_at` lo
 * garantisce: senza, il riepilogo di domani ripeterebbe tutto quello di oggi
 * finché il cliente non apre la piattaforma, e un cliente che riceve tre
 * giorni di fila la stessa mail la archivia senza leggerla.
 *
 * `digested_at` e non `read_at`: sono due fatti diversi. Una notifica
 * riassunta in un'email resta **non letta** nella campanella, perché il
 * cliente non l'ha ancora aperta.
 */
#[Signature('fianca:send-client-digest')]
#[Description('Invia a ogni utente cliente il riepilogo giornaliero delle sue notifiche')]
class SendClientDigest extends Command
{
    use RunsPerTenant;

    public function handle(): int
    {
        // Una volta per studio: dentro, la configurazione e i dati
        // sono quelli di quello studio. Vedi RunsPerTenant.
        return $this->eachTenant(fn (): int => $this->perStudio());
    }

    private function perStudio(): int
    {
        $recipients = User::query()
            ->where('role', UserRole::Client->value)
            ->whereNotNull('client_id')
            ->whereNotNull('email')
            // La preferenza dell'utente. Default true: un cliente che non
            // riceve nulla non torna in piattaforma.
            ->where('email_digest_enabled', true)
            ->with(['client:id,company_name', 'companies:id,company_name'])
            ->get();

        $sent = 0;
        $skipped = 0;

        foreach ($recipients as $user) {
            $notifications = ClientNotification::query()
                // Tutte le aziende che segue: resta una sola email al giorno.
                ->forAllCompaniesOf($user)
                ->unread()
                ->notYetDigested()
                ->orderByDesc('created_at')
                ->get()
                // Prima quelle che chiedono qualcosa.
                ->sortByDesc(fn (ClientNotification $n): bool => $n->type->requiresAction())
                ->values();

            if ($notifications->isEmpty()) {
                $skipped++;

                continue;
            }

            try {
                Mail::to($user->email)->send(new ClientDigestMail(
                    recipient: $user,
                    companyName: $user->client->company_name ?? '',
                    notifications: $notifications,
                    companyNames: $user->companies->count() > 1
                        ? $user->companies->pluck('company_name', 'id')->all()
                        : [],
                ));

                /*
                 * Si segna SOLO dopo l'invio riuscito.
                 *
                 * Segnandolo prima, un SMTP giù farebbe sparire quelle
                 * notifiche da ogni riepilogo futuro: il cliente non
                 * saprebbe mai che gli serviva un documento.
                 */
                ClientNotification::query()
                    ->whereIn('id', $notifications->pluck('id'))
                    ->update(['digested_at' => now()]);

                $sent++;
            } catch (Throwable $exception) {
                // Un indirizzo non valido non deve fermare gli altri invii.
                Log::warning('[Area Cliente] Riepilogo non inviato.', [
                    'user_id' => $user->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $this->info(sprintf(
            'Riepiloghi inviati: %d. Destinatari senza novità: %d.',
            $sent,
            $skipped
        ));

        return self::SUCCESS;
    }
}
