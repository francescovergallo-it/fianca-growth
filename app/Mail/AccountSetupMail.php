<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Il link per scegliere la password, mandato dallo studio.
 *
 * Due occasioni, un solo messaggio: l'utente appena creato (`$welcome`) e chi
 * ha dimenticato la password e l'ha detto all'amministratore. In nessuno dei
 * due casi la password la conosce qualcun altro.
 */
class AccountSetupMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $url,
        public bool $welcome,
        public string $sentByName,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->welcome
                ? 'Il tuo accesso a '.config('app.name')
                : 'Scegli una nuova password per '.config('app.name'),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.account-setup',
            with: [
                'url' => $this->url,
                'welcome' => $this->welcome,
                'name' => $this->user->name,
                'roleLabel' => $this->user->role?->label(),
                'sentByName' => $this->sentByName,
                'hours' => (int) (config('auth.passwords.account_setup.expire', 4320) / 60),
            ],
        );
    }
}
