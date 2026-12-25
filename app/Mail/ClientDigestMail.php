<?php

namespace App\Mail;

use App\Models\ClientNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/**
 * Riepilogo giornaliero per l'utente cliente: una sola email al giorno, che
 * dice quante cose ci sono e porta all'area riservata.
 *
 * Non dice quali (scelta del committente, 25/12/2026): una casella di posta non
 * è un posto dove mettere pratiche, importi e nomi, e l'accesso lascia traccia.
 */
class ClientDigestMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param  Collection<int, ClientNotification>  $notifications */
    public function __construct(private readonly Collection $notifications) {}

    public function envelope(): Envelope
    {
        $azioni = $this->actions();

        // L'oggetto dice se c'è qualcosa da fare: «Hai 4 notifiche» non si apre.
        $subject = '['.config('fianca.product.name').'] '.match (true) {
            $azioni === 1 => 'C\'è una cosa da fare per voi',
            $azioni > 1 => "Ci sono {$azioni} cose da fare per voi",
            default => 'Ci sono novità per voi',
        };

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.clients.digest',
            with: [
                'azioni' => $this->actions(),
                'aggiornamenti' => $this->notifications->count() - $this->actions(),
            ],
        );
    }

    private function actions(): int
    {
        return $this->notifications->filter(fn (ClientNotification $n): bool => $n->type->requiresAction())->count();
    }
}
