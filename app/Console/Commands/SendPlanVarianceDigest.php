<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPerTenant;
use App\Enums\UserRole;
use App\Mail\PlanVarianceDigestMail;
use App\Models\User;
use App\Services\Monitoring\PlanVarianceDigestBuilder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Riepilogo settimanale «programmato contro fatto», una mail per operatore.
 *
 * Perché questo si manda anche quando è tutto a posto, e il digest
 * giornaliero no
 * ----------------------------------------------------------------------
 * Sono due cose diverse. Il digest giornaliero degli avvisi è una **coda di
 * lavoro**: se è vuota non si manda niente, perché una mail quotidiana
 * «tutto a posto» insegna a ignorare il mittente proprio nei giorni in cui
 * conta.
 *
 * Questo è un **riepilogo di stato**: «settimana in ordine, nessun ritardo,
 * tre pratiche in corso» è informazione, e la conferma settimanale è metà
 * del valore. Chi lo riceve lo legge per sapere come sta il suo portafoglio,
 * non per smaltire una lista.
 *
 * Non si manda a chi non ha niente da riepilogare: un operatore senza clienti
 * assegnati riceverebbe una mail vuota ogni lunedì.
 */
#[Signature('fianca:send-plan-variance-digest')]
#[Description('Invia a ogni operatore il riepilogo settimanale programmato contro fatto sui clienti che segue')]
class SendPlanVarianceDigest extends Command
{
    use RunsPerTenant;

    public function handle(PlanVarianceDigestBuilder $builder): int
    {
        // Una volta per studio: dentro, la configurazione e i dati
        // sono quelli di quello studio. Vedi RunsPerTenant.
        return $this->eachTenant(fn (): int => $this->perStudio($builder));
    }

    private function perStudio(PlanVarianceDigestBuilder $builder): int
    {
        $recipients = User::query()
            ->whereIn('role', UserRole::group('write'))
            ->whereNotNull('email')
            /*
             * La stessa preferenza del riepilogo dell'Area Cliente.
             *
             * `email_digest_enabled` governa i riepiloghi AUTOMATICI
             * dell'utente, qualunque sia il suo ruolo. Una seconda colonna
             * per lo staff avrebbe prodotto due interruttori da spiegare per
             * la stessa cosa: «non mandarmi riepiloghi via email».
             *
             * Il digest giornaliero degli AVVISI non la guarda, e non deve:
             * quello è la coda di lavoro dello studio, non un riepilogo.
             */
            ->where('email_digest_enabled', true)
            ->orderBy('id')
            ->get();

        $inviati = 0;
        $saltati = 0;

        foreach ($recipients as $user) {
            $digest = $builder->forUser($user);

            if (($digest['totals']['clients'] ?? 0) === 0) {
                // Nessun cliente con commesse o pratiche: non c'è niente da
                // riepilogare, e una mail vuota ogni lunedì è peggio di
                // nessuna mail.
                $saltati++;

                continue;
            }

            try {
                Mail::to($user->email)->send(new PlanVarianceDigestMail($user, $digest));
                $inviati++;
            } catch (Throwable $exception) {
                // Un indirizzo non valido non deve fermare gli altri invii.
                Log::warning('[Monitoraggio] Riepilogo settimanale non inviato.', [
                    'user_id' => $user->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $this->info(sprintf(
            'Riepiloghi settimanali inviati: %d. Destinatari senza portafoglio: %d.',
            $inviati,
            $saltati
        ));

        return self::SUCCESS;
    }
}
