<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Email di prova inviata dall'Area Configurazioni per verificare l'SMTP.
 * Non contiene dati di clienti né credenziali.
 */
class SettingsTestMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $requestedBy,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Prova di invio — '.config('app.name'),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.settings-test',
            with: [
                'requestedBy' => $this->requestedBy,
                'host' => (string) config('mail.mailers.smtp.host'),
                'sentAt' => now()->format('d/m/Y H:i'),
            ],
        );
    }
}
