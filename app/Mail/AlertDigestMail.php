<?php

namespace App\Mail;

use App\Models\Alert;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/**
 * Riepilogo giornaliero degli avvisi, per operatore.
 *
 * Una mail per persona con i SUOI clienti, non una mail per avviso: dieci mail
 * al giorno si smette di leggerle dopo una settimana.
 *
 * Non contiene dati sensibili oltre il nome dell'azienda e il testo
 * dell'avviso: nessun importo di bilancio, nessun documento. Chi vuole i
 * dettagli apre la piattaforma, dove l'accesso è tracciato.
 */
class AlertDigestMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  Collection<int, Alert>  $alerts
     */
    public function __construct(
        public readonly User $recipient,
        public readonly Collection $alerts,
    ) {}

    public function envelope(): Envelope
    {
        $blocking = $this->alerts
            ->filter(fn (Alert $alert): bool => $alert->severity->blocksProgress())
            ->count();

        // Il numero degli avvisi bloccanti nell'oggetto: è ciò che fa aprire
        // la mail oggi invece di domani.
        $subject = $blocking > 0
            ? sprintf(
                '[%s] %d avvisi, di cui %d da sbloccare',
                config('fianca.product.name'),
                $this->alerts->count(),
                $blocking
            )
            : sprintf(
                '[%s] %d avvisi da gestire',
                config('fianca.product.name'),
                $this->alerts->count()
            );

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.alerts.digest',
            with: [
                'recipientName' => $this->recipient->name,
                'groups' => $this->alerts
                    ->groupBy(fn (Alert $alert): string => $alert->client->company_name ?? 'Senza azienda'),
            ],
        );
    }
}
