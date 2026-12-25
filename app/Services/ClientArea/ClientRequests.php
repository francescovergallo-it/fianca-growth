<?php

namespace App\Services\ClientArea;

use App\Enums\AlertType;
use App\Enums\ClientNotificationType;
use App\Models\GrantApplication;
use App\Models\MessageThread;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Messaging\MessageThreadService;
use App\Services\Notifications\ClientNotifier;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Una richiesta del cliente: la conversazione dove si risponde, l'avviso che
 * fa partire il lavoro dello studio e la conferma nella sua campanella.
 */
class ClientRequests
{
    /** Oltre, dieci avvisi sullo stesso tema non li lavora nessuno. */
    private const MAX_OPEN = 10;

    public function __construct(
        private readonly AlertEngine $alerts,
        private readonly ClientNotifier $notifier,
        private readonly MessageThreadService $threads,
    ) {}

    /** @throws RuntimeException se ce ne sono già troppe aperte */
    public function open(User $user, string $message, ?GrantApplication $application, string $subject = ''): MessageThread
    {
        $client = $user->client ?? throw new RuntimeException('Il vostro accesso non è collegato a un\'azienda.');

        if ($this->alerts->openClientRequestsFor((int) $client->id) >= self::MAX_OPEN) {
            throw new RuntimeException('Avete già diverse richieste in sospeso: le stiamo lavorando. Se è urgente, chiamateci.');
        }

        // Prima la conversazione: se non si apre, un avviso per lo studio
        // farebbe inseguire una richiesta che non esiste.
        $thread = $this->threads->openByClient($user, $subject, $message, $application);

        $alert = $this->alerts->raise(
            type: AlertType::ClientRequest,
            // Due richieste sono due avvisi: una deduplica farebbe sparire la seconda.
            dedupeKey: 'client_request:'.Str::ulid(),
            clientId: (int) $client->id,
            staffMessage: sprintf("Richiesta da %s (%s):\n\n%s", $user->name, $client->company_name, $message),
            attributes: [
                'tenant_id' => $client->tenant_id ?? 'default',
                'grant_application_id' => $application?->id,
                'client_message' => 'Abbiamo ricevuto la vostra richiesta: vi rispondiamo noi.',
                'context' => ['client_request' => true, 'asked_by' => $user->id, 'thread_id' => $thread->id],
            ],
        );

        $this->notifier->notify(
            client: $client,
            type: ClientNotificationType::Messaggio,
            title: 'Richiesta inviata',
            body: "Abbiamo ricevuto questa vostra richiesta e vi rispondiamo noi:\n\n".$message,
            dedupeKey: 'client_request_sent:'.$alert->id,
            context: [
                'alert_id' => $alert->id,
                'application_id' => $application?->id,
                'route' => 'client-area.threads.show',
                'parameter' => $thread->id,
            ],
        );

        return $thread;
    }
}
