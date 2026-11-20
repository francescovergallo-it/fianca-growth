<?php

namespace App\Services\Messaging;

use App\Models\MessageThread;
use App\Models\ThreadMessage;
use App\Models\User;
use App\Services\Messaging\Contracts\InboundMail;
use App\Services\Messaging\Contracts\InboundMailSource;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Trasforma le email in arrivo in messaggi dentro un filo.
 *
 * Scritto adesso, con la sorgente ancora da decidere, per una ragione: quando
 * la sorgente arriverà, la parte difficile — chi è il mittente, a quale filo
 * appartiene, cosa si fa se non si capisce — sarà già decisa e verificata. È
 * la stessa logica della consegna all'hub per le fatture.
 *
 * Le tre decisioni che valgono più del codice
 * -------------------------------------------
 * 1. **Un mittente che non si riconosce non apre niente.** L'email viene
 *    lasciata dov'è e segnalata. Creare un filo da un indirizzo sconosciuto
 *    vorrebbe dire che chiunque, scrivendo a quella casella, mette una riga
 *    nella piattaforma di uno studio — e la riga sembrerebbe di un cliente.
 * 2. **Una risposta va nel filo a cui risponde**, riconosciuto dal marcatore
 *    che mettiamo nelle email in uscita. Senza, ogni risposta aprirebbe un
 *    filo nuovo e la conversazione si spezzerebbe.
 * 3. **La stessa email non diventa due messaggi.** Lo garantisce un indice
 *    unico su `external_id`, non un controllo in questo codice: un controllo
 *    si dimentica, un vincolo no.
 */
class InboundMailImporter
{
    public function __construct(
        private readonly InboundMailSource $source,
        private readonly MessageThreadService $threads,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function import(int $limit = 50): array
    {
        if (! $this->source->isConfigured()) {
            return [
                'configured' => false,
                'imported' => 0,
                'skipped' => [],
            ];
        }

        $importate = 0;
        $scartate = [];

        foreach ($this->source->fetch($limit) as $mail) {
            try {
                $esito = $this->importOne($mail);

                if ($esito === null) {
                    $scartate[] = [
                        'from' => $mail->fromAddress,
                        'subject' => $mail->subject,
                        'reason' => 'Mittente non riconosciuto fra gli utenti dei clienti.',
                    ];

                    /*
                     * Non si fa `acknowledge`: l'email resta da lavorare.
                     *
                     * Segnarla lavorata la farebbe sparire da entrambe le
                     * parti — non è in piattaforma e non è più in casella — e
                     * il cliente resterebbe convinto di aver scritto.
                     */
                    continue;
                }

                $this->source->acknowledge($mail);
                $importate++;
            } catch (Throwable $exception) {
                Log::warning('[Email in arrivo] Non importata.', [
                    'external_id' => $mail->externalId,
                    'message' => $exception->getMessage(),
                ]);

                $scartate[] = [
                    'from' => $mail->fromAddress,
                    'subject' => $mail->subject,
                    'reason' => $exception->getMessage(),
                ];
            }
        }

        return [
            'configured' => true,
            'imported' => $importate,
            'skipped' => $scartate,
        ];
    }

    /**
     * Una email. Null se il mittente non si riconosce.
     */
    public function importOne(InboundMail $mail): ?ThreadMessage
    {
        $autore = $this->resolveAuthor($mail->fromAddress);

        if ($autore === null) {
            return null;
        }

        $esistente = $this->existingThread($mail, $autore);

        /*
         * Un filo nuovo nasce già con il suo primo messaggio.
         *
         * Aprirlo e poi aggiungere il testo scriverebbe il messaggio due
         * volte: `openByClient()` lo appende da sé, e per questo riceve la
         * provenienza invece di assumere «scritto in piattaforma».
         */
        if ($esistente === null) {
            $thread = $this->threads->openByClient(
                user: $autore,
                subject: $mail->subject,
                body: $mail->body,
                source: ThreadMessage::SOURCE_EMAIL,
                externalId: $mail->externalId,
            );

            return $thread->messages()->orderByDesc('id')->firstOrFail();
        }

        return $this->threads->append(
            thread: $esistente,
            body: $mail->body,
            side: MessageThread::SIDE_CLIENT,
            author: $autore,
            source: ThreadMessage::SOURCE_EMAIL,
            externalId: $mail->externalId,
        );
    }

    /**
     * Chi ha scritto: un utente cliente con quell'indirizzo.
     *
     * Solo utenti **cliente**: un'email che arriva dall'indirizzo di un
     * operatore non è un messaggio del cliente, e registrarla come tale
     * falserebbe lo stato del filo e l'elenco di chi deve rispondere.
     */
    private function resolveAuthor(string $address): ?User
    {
        $pulito = strtolower(trim($address));

        if ($pulito === '') {
            return null;
        }

        return User::query()
            ->whereRaw('LOWER(email) = ?', [$pulito])
            ->where('role', 'client')
            ->whereNotNull('client_id')
            ->first();
    }

    /**
     * Il filo a cui l'email risponde, se c'è.
     *
     * Si usa il marcatore, verificando che il filo sia **dell'azienda di chi
     * scrive**: senza quel controllo, un marcatore copiato in una email
     * farebbe scrivere nel filo di un'altra azienda.
     *
     * Senza marcatore si torna null, e il chiamante apre un filo nuovo:
     * attaccare l'email al filo più recente «perché probabilmente è quello»
     * produrrebbe risposte dentro conversazioni che non c'entrano.
     */
    private function existingThread(InboundMail $mail, User $autore): ?MessageThread
    {
        if ($mail->threadId === null) {
            return null;
        }

        return MessageThread::query()
            ->where('client_id', $autore->client_id)
            ->whereKey($mail->threadId)
            ->first();
    }
}
