<?php

namespace App\Services\Notifications;

use App\Enums\ClientNotificationType;
use App\Models\GrantApplicationDocument;
use App\Models\GrantDocumentChange;
use Illuminate\Support\Collection;

/**
 * Un messaggio solo per cliente con tutto quello che è cambiato.
 */
class DocumentChangeNotice
{
    public function __construct(private readonly ClientNotifier $notifier) {}

    /**
     * @param  bool  $email  entra anche nel riepilogo email del mattino
     * @return int quanti avvisi sono nati adesso
     */
    public function send(string $batch, bool $email): int
    {
        $changes = GrantDocumentChange::query()->where('batch', $batch)
            ->with(['application.client', 'application.program:id,name'])->orderBy('id')->get()
            ->filter(fn (GrantDocumentChange $c): bool => $c->application?->client !== null);

        $sent = 0;

        foreach ($changes->groupBy(fn (GrantDocumentChange $c): int => (int) $c->application?->client_id) as $clientId => $own) {
            $byApplication = $own->groupBy('grant_application_id');
            $asked = false;
            $lines = [];

            foreach ($byApplication as $applicationId => $rows) {
                [$needed, $dropped] = $this->relevant((int) $applicationId, $rows);
                $asked = $asked || $needed !== [];
                $text = trim(
                    ($needed === [] ? '' : 'servono anche: '.implode(', ', $needed).'. ')
                    .($dropped === [] ? '' : ($needed === [] ? 'non servono più: ' : 'Non servono più: ').implode(', ', $dropped).'.')
                );

                if ($text !== '') {
                    $code = $rows->first()?->application?->code;
                    $lines[] = ($byApplication->count() > 1 && $code !== null ? "Pratica {$code}: " : 'Per la vostra pratica ').$text;
                }
            }

            $client = $own->first()?->application?->client;

            if ($lines === [] || $client === null) {
                continue;
            }

            $single = $byApplication->count() === 1;
            $sent += $this->notifier->notify(
                client: $client,
                type: $asked ? ClientNotificationType::AzioneRichiesta : ClientNotificationType::PraticaAggiornata,
                title: $asked ? 'Nuovi documenti da caricare' : 'Alcuni documenti non servono più',
                body: sprintf('Bando «%s». %s', $own->first()?->application?->program?->name, implode(' ', $lines)),
                dedupeKey: "document-changes:{$batch}:{$clientId}",
                context: [
                    'application_id' => $single ? (int) $byApplication->keys()->first() : null,
                    'route' => $single ? 'client-area.applications.show' : 'client-area.index',
                    'parameter' => $single ? (int) $byApplication->keys()->first() : null,
                    'digested' => ! $email,
                ],
            );
        }

        return $sent;
    }

    /**
     * Solo quello che il cliente può vedere o fare adesso: niente fasi chiuse,
     * niente documenti già trovati in archivio.
     *
     * @param  Collection<int, GrantDocumentChange>  $changes
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private function relevant(int $applicationId, Collection $changes): array
    {
        $visible = GrantApplicationDocument::query()->where('grant_application_id', $applicationId)
            ->inOpenPhases()->outstanding()->pluck('id');
        $title = fn (GrantDocumentChange $c): string => $c->title.($c->phase_number > 1 ? ' ('.$c->phase->label($c->phase_number).')' : '');

        return [
            $changes->whereIn('action', [GrantDocumentChange::ADDED, GrantDocumentChange::MANDATORY])
                ->whereIn('grant_application_document_id', $visible)->map($title)->values()->all(),
            $changes->where('action', GrantDocumentChange::REMOVED)->map($title)->values()->all(),
        ];
    }
}
