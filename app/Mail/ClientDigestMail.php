<?php

namespace App\Mail;

use App\Models\ClientNotification;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/**
 * Riepilogo giornaliero per l'utente cliente.
 *
 * **Una sola email al giorno**, per scelta del committente. Le notifiche
 * vivono in piattaforma; l'email serve a far tornare il cliente, non a
 * raccontargli tutto. Una mail per evento è utile la prima settimana e
 * insopportabile al terzo mese, e a quel punto non le apre più nemmeno
 * quando una conta.
 *
 * Quello che chiede un'azione viene prima: se la mail viene letta per metà,
 * deve essere la metà che gli serve.
 *
 * Non contiene importi, nomi di documenti allegati né dettagli di pratica.
 * Titolo e testo della notifica sono già scritti per il cliente, e il resto
 * sta in piattaforma, dove l'accesso è tracciato. Una casella di posta non è
 * un posto dove mettere i numeri di un'azienda.
 */
class ClientDigestMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  Collection<int, ClientNotification>  $notifications
     * @param  array<int, string>  $companyNames  Per id; vuoto se ne segue una sola.
     */
    public function __construct(
        public readonly User $recipient,
        public readonly string $companyName,
        public readonly Collection $notifications,
        public readonly array $companyNames = [],
    ) {}

    public function envelope(): Envelope
    {
        $azioni = $this->notifications
            ->filter(fn (ClientNotification $n): bool => $n->type->requiresAction())
            ->count();

        /*
         * L'oggetto dice se c'è qualcosa da fare.
         *
         * «Hai 4 notifiche» non fa aprire niente: il cliente deve capire dal
         * solo oggetto se la mail riguarda un suo compito o è un
         * aggiornamento.
         */
        $subject = $azioni > 0
            ? sprintf(
                '[%s] Servono %d cose da voi',
                config('fianca.product.name'),
                $azioni
            )
            : sprintf(
                '[%s] Aggiornamenti sulle vostre pratiche',
                config('fianca.product.name')
            );

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.clients.digest',
            with: [
                'recipientName' => $this->recipient->name,
                'companyName' => $this->companyName,
                'companyNames' => $this->companyNames,
                'azioni' => $this->notifications
                    ->filter(fn (ClientNotification $n): bool => $n->type->requiresAction())
                    ->values(),
                'aggiornamenti' => $this->notifications
                    ->reject(fn (ClientNotification $n): bool => $n->type->requiresAction())
                    ->values(),
            ],
        );
    }
}
