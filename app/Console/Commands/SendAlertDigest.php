<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPerTenant;
use App\Enums\AlertType;
use App\Enums\UserRole;
use App\Mail\AlertDigestMail;
use App\Models\Alert;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Riepilogo giornaliero degli avvisi, una mail per operatore.
 *
 * Una mail per persona con i suoi clienti, non una mail per avviso: dieci mail
 * al giorno si smette di leggerle dopo una settimana, e a quel punto il
 * sistema di avvisi non esiste più.
 *
 * Chi non ha avvisi non riceve nulla: una mail «nessun avviso» ogni mattina
 * insegna a ignorare il mittente.
 */
#[Signature('fianca:send-alert-digest')]
#[Description('Invia a ogni operatore il riepilogo degli avvisi sui clienti che segue')]
class SendAlertDigest extends Command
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
            ->whereIn('role', UserRole::group('write'))
            ->whereNotNull('email')
            ->get();

        $sent = 0;
        $skipped = 0;

        foreach ($recipients as $user) {
            $alerts = Alert::query()
                ->visibleTo($user)
                ->open()
                // Gli avvisi di lavoro restano in-app: in questo giro niente
                // email. E comunque andrebbero al solo incaricato, non a tutti
                // quelli che vedono il cliente, come fa il riepilogo.
                ->where('type', '!=', AlertType::WorkAssigned->value)
                // I bandi senza scadenza si segnalano una volta, in-app: ogni
                // mattina a tutti nasconderebbero gli avvisi sui clienti.
                ->where('type', '!=', AlertType::ProgramDeadlineUnverified->value)
                // Stessa ragione: è una coda di lavoro, si guarda nel catalogo.
                ->where('type', '!=', AlertType::ProgramsToValidate->value)
                ->where('type', '!=', AlertType::DocumentsToRecognize->value)
                ->where('type', '!=', AlertType::ProgramSourceDiffers->value)
                // Una riapertura può durare pochi giorni: entra nel riepilogo,
                // ma una volta sola, quella dopo che è stata trovata.
                ->where(fn ($query) => $query
                    ->where('type', '!=', AlertType::ProgramReopening->value)
                    ->orWhere('created_at', '>=', Carbon::now('Europe/Rome')->previousWeekday()->setTime(8, 0)->utc()))
                ->with(['client:id,company_name', 'application:id,code'])
                ->orderByDesc('severity')
                ->orderBy('due_date')
                ->get();

            if ($alerts->isEmpty()) {
                // Nessuna mail «tutto a posto»: insegnerebbe a ignorare il
                // mittente proprio nei giorni in cui conta.
                $skipped++;

                continue;
            }

            try {
                Mail::to($user->email)->send(new AlertDigestMail($user, $alerts));
                $sent++;
            } catch (Throwable $exception) {
                // Un indirizzo non valido o un SMTP giù non devono far
                // fallire l'invio agli altri.
                Log::warning('[Avvisi] Riepilogo non inviato.', [
                    'user_id' => $user->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $this->info(sprintf('Riepiloghi inviati: %d. Destinatari senza avvisi: %d.', $sent, $skipped));

        return self::SUCCESS;
    }
}
