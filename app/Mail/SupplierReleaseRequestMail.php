<?php

namespace App\Mail;

use App\Models\SupplierRelease;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * La richiesta di liberatoria al fornitore.
 *
 * Il facsimile in allegato, e il link monouso per rimandare il documento
 * firmato. Il link è l'unica cosa che il fornitore deve usare: senza, la
 * liberatoria torna per email all'impresa, che la gira allo studio, che la
 * carica — tre passaggi in cui si perde.
 *
 * [CHIEDERE] Chi la spedisce: oggi parte dal mittente della piattaforma, a
 * nome dello studio. Se deve partire dall'impresa, cambia il mittente e chi il
 * fornitore richiama se non capisce.
 */
class SupplierReleaseRequestMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public SupplierRelease $release,
        public string $uploadUrl,
        public string $pdf,
        public string $pdfName,
    ) {}

    public function envelope(): Envelope
    {
        $impresa = $this->release->procurement?->application?->client?->company_name;

        return new Envelope(
            subject: 'Dichiarazione liberatoria'.($impresa ? ' — '.$impresa : ''),
        );
    }

    public function content(): Content
    {
        $acquisto = $this->release->procurement;

        return new Content(
            view: 'emails.supplier-release',
            with: [
                'companyName' => $acquisto?->application?->client?->company_name,
                'procurementDescription' => $acquisto?->description,
                'uploadUrl' => $this->uploadUrl,
                'expiresAt' => $this->release->upload_token_expires_at,
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn (): string => $this->pdf, $this->pdfName)
                ->withMime('application/pdf'),
        ];
    }
}
