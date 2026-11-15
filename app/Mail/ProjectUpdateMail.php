<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ProjectUpdateMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public array $payload,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->payload['subject'],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.project-update',
            with: [
                'payload' => $this->payload,
            ],
        );
    }

    public function attachments(): array
    {
        $attachments = [];

        if (! empty($this->payload['attachments']['csv'])) {
            $attachments[] = Attachment::fromData(
                fn () => $this->payload['attachments']['csv']['content'],
                $this->payload['attachments']['csv']['name']
            )->withMime('text/csv');
        }

        if (! empty($this->payload['attachments']['xlsx'])) {
            $attachments[] = Attachment::fromData(
                fn () => $this->payload['attachments']['xlsx']['content'],
                $this->payload['attachments']['xlsx']['name']
            )->withMime('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        }

        return $attachments;
    }
}
