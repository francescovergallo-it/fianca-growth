<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Riepilogo settimanale «programmato contro fatto», per operatore.
 *
 * Una mail il lunedì mattina, con i clienti che segue. Non contiene importi
 * di contributo né dati di bilancio: azioni in ritardo, giornate previste
 * contro consuntivate e scadenze vicine. Chi vuole i numeri apre la
 * piattaforma, dove l'accesso è registrato.
 *
 * L'oggetto porta il numero dei ritardi, perché è quello che decide se la
 * mail si apre lunedì o giovedì.
 */
class PlanVarianceDigestMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $digest
     */
    public function __construct(
        public readonly User $recipient,
        public readonly array $digest,
    ) {}

    public function envelope(): Envelope
    {
        $ritardi = (int) ($this->digest['totals']['late_actions'] ?? 0);
        $scadenze = (int) ($this->digest['totals']['deadlines_soon'] ?? 0);
        $prodotto = config('fianca.product.name');

        if ($ritardi === 0 && $scadenze === 0) {
            return new Envelope(
                subject: sprintf('[%s] Settimana in ordine', $prodotto)
            );
        }

        if ($ritardi === 0) {
            return new Envelope(
                subject: sprintf('[%s] %d scadenze in arrivo', $prodotto, $scadenze)
            );
        }

        return new Envelope(subject: sprintf(
            '[%s] %d azioni in ritardo%s',
            $prodotto,
            $ritardi,
            $scadenze > 0 ? sprintf(' e %d scadenze in arrivo', $scadenze) : ''
        ));
    }

    public function content(): Content
    {
        $clienti = $this->digest['clients'] ?? [];

        // Prima le aziende che richiedono attenzione: se la mail viene letta
        // per metà, deve essere la metà che conta.
        usort(
            $clienti,
            fn (array $a, array $b): int => ($b['needs_attention'] <=> $a['needs_attention'])
                ?: ($b['late_actions'] <=> $a['late_actions'])
        );

        return new Content(
            markdown: 'emails.monitoring.plan-variance-digest',
            with: [
                'recipientName' => $this->recipient->name,
                'totals' => $this->digest['totals'] ?? [],
                'clients' => $clienti,
                'deadlineDays' => $this->digest['deadline_days'] ?? 30,
                'hoursPerDay' => $this->digest['hours_per_day'] ?? 8,
                'allClear' => (bool) ($this->digest['all_clear'] ?? false),
            ],
        );
    }
}
