<?php

namespace App\Mail;

use App\Models\UserInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class UserInvitationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public UserInvitation $invitation,
        public string $acceptUrl,
        public string $invitedByName,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Invito ad accedere a '.config('app.name'),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.user-invitation',
            with: [
                'acceptUrl' => $this->acceptUrl,
                'invitedByName' => $this->invitedByName,
                'expiresAt' => $this->invitation->expires_at,
                'roleLabel' => $this->invitation->role->label(),
                'companyName' => $this->invitation->client?->company_name,
            ],
        );
    }
}
