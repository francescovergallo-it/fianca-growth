<?php

namespace App\Services\Clients;

use App\Enums\AlertType;
use App\Enums\AuditAction;
use App\Enums\ClientNotificationType;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientProfileProposal;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Audit\AuditLogger;
use App\Services\Notifications\ClientNotifier;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Il cliente propone, lo studio conferma.
 *
 * Una proposta aperta per azienda: chi la corregge aggiorna quella, e lo
 * studio trova una cosa sola da guardare.
 */
class ProfileProposalService
{
    public function __construct(
        private readonly AlertEngine $alerts,
        private readonly ClientNotifier $notifier,
        private readonly AuditLogger $audit,
    ) {}

    public function pendingFor(Client $client): ?ClientProfileProposal
    {
        return $client->profileProposals()
            ->where('status', ClientProfileProposal::STATUS_PENDING)
            ->latest('id')
            ->first();
    }

    /**
     * Registra le differenze rispetto alla scheda. Null se non ce ne sono:
     * in quel caso una proposta aperta si ritira.
     *
     * @param  array<string, string|null>  $values  Già normalizzati e validati.
     */
    public function submit(Client $client, User $actor, array $values): ?ClientProfileProposal
    {
        $proposal = DB::transaction(function () use ($client, $actor, $values): ?ClientProfileProposal {
            // Due persone della stessa azienda che salvano insieme non devono
            // aprire due proposte.
            $client = Client::query()->whereKey($client->id)->lockForUpdate()->firstOrFail();

            $changes = $this->differences($client, $values);
            $pending = $this->pendingFor($client);

            if ($changes === []) {
                $pending?->delete();

                return null;
            }

            if ($pending === null) {
                return ClientProfileProposal::query()->create([
                    'tenant_id' => $client->tenant_id ?? 'default',
                    'client_id' => $client->id,
                    'proposed_changes' => $changes,
                    'revision' => 1,
                    'status' => ClientProfileProposal::STATUS_PENDING,
                    'submitted_by' => $actor->id,
                    'submitted_at' => now(),
                ]);
            }

            $pending->update([
                'proposed_changes' => $changes,
                'revision' => $pending->revision + 1,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
            ]);

            return $pending;
        });

        if ($proposal === null) {
            $this->closeAlert($client, $actor, 'Il cliente ha ritirato le modifiche.');

            return null;
        }

        $fields = array_keys($proposal->proposed_changes);

        $this->alerts->raise(
            type: AlertType::ClientProfileProposed,
            dedupeKey: $this->alertKey($client),
            clientId: (int) $client->id,
            staffMessage: sprintf(
                '%s ha aggiornato i dati di %s: %s. Si confermano dalla scheda dell\'azienda.',
                $actor->name,
                $client->company_name,
                implode(', ', $this->labels($fields))
            ),
            attributes: ['tenant_id' => $client->tenant_id ?? 'default'],
        );

        $this->audit->log(
            action: AuditAction::ClientProfileProposed,
            subject: $client,
            meta: ['campi' => $fields],
            actor: $actor,
            clientId: $client->id,
        );

        return $proposal;
    }

    /**
     * Scrive sulla scheda i campi accettati; gli altri restano com'erano.
     *
     * @param  array<int, string>  $accepted
     */
    public function decide(ClientProfileProposal $proposal, User $actor, array $accepted, int $revision, ?string $note): void
    {
        [$client, $accepted, $refused] = DB::transaction(function () use ($proposal, $actor, $accepted, $revision, $note): array {
            // Il blocco sull'azienda è lo stesso di submit().
            $client = Client::query()->whereKey($proposal->client_id)->lockForUpdate()->firstOrFail();
            $proposal = ClientProfileProposal::query()->whereKey($proposal->id)->first();

            if ($proposal === null || $proposal->status !== ClientProfileProposal::STATUS_PENDING) {
                throw new RuntimeException('Questa proposta è già stata valutata o ritirata.');
            }

            if ($proposal->revision !== $revision) {
                throw new RuntimeException(
                    'Nel frattempo il cliente ha cambiato la proposta: non è stato salvato nulla. Riguardala e conferma di nuovo.'
                );
            }

            $fields = array_keys($proposal->proposed_changes);
            $accepted = array_values(array_intersect($fields, $accepted));
            $refused = array_values(array_diff($fields, $accepted));

            if ($refused !== [] && blank($note)) {
                throw new RuntimeException('Scrivi perché non accetti alcuni dati: il cliente lo legge.');
            }

            if ($accepted !== []) {
                $client->update([
                    ...Arr::only($proposal->proposed_changes, $accepted),
                    'updated_by' => $actor->id,
                ]);
            }

            $proposal->update([
                'status' => ClientProfileProposal::STATUS_REVIEWED,
                'accepted_fields' => $accepted,
                'review_note' => $note,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ]);

            return [$client, $accepted, $refused];
        });

        $this->closeAlert($client, $actor, 'Proposta valutata.');

        $this->audit->log(
            action: AuditAction::ClientProfileReviewed,
            subject: $client,
            meta: ['accettati' => $accepted, 'non_accettati' => $refused],
            actor: $actor,
            clientId: $client->id,
        );

        $this->notifier->notify(
            client: $client,
            type: ClientNotificationType::Messaggio,
            title: $refused === [] ? 'Dati aziendali confermati' : 'Dati aziendali: alcuni da rivedere',
            body: $refused === []
                ? 'Abbiamo confermato i dati che avete inviato.'
                : 'Non confermati: '.implode(', ', $this->labels($refused)).".\n\n".$note,
            dedupeKey: 'client_profile_reviewed:'.$proposal->id,
            context: ['route' => 'client-area.profile.show'],
        );
    }

    /**
     * @param  array<string, string|null>  $values
     * @return array<string, string|null>
     */
    public function differences(Client $client, array $values): array
    {
        $current = $this->currentValues($client);

        return array_filter(
            Arr::only($values, array_keys(CompanyProfileFields::LABELS)),
            fn (?string $value, string $field): bool => $value !== $current[$field],
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * @return array<string, string|null>
     */
    public function currentValues(Client $client): array
    {
        $values = [];

        foreach (array_keys(CompanyProfileFields::LABELS) as $field) {
            $value = $client->getAttribute($field);
            $values[$field] = blank($value) ? null : (string) $value;
        }

        return $values;
    }

    /**
     * Quello che lo studio deve confrontare, riga per riga.
     *
     * @return array<string, mixed>|null
     */
    public function reviewPayload(Client $client): ?array
    {
        $pending = $this->pendingFor($client);

        if ($pending === null) {
            return null;
        }

        $current = $this->currentValues($client);

        return [
            'id' => $pending->id,
            'revision' => $pending->revision,
            'submitted_by' => $pending->submitter?->name,
            'submitted_at' => $pending->submitted_at?->toDateString(),
            'rows' => array_map(fn (string $field): array => [
                'field' => $field,
                'label' => CompanyProfileFields::LABELS[$field] ?? $field,
                'current' => $current[$field] ?? null,
                'proposed' => $pending->proposed_changes[$field],
            ], array_keys($pending->proposed_changes)),
        ];
    }

    /**
     * @param  array<int, string>  $fields
     * @return array<int, string>
     */
    private function labels(array $fields): array
    {
        return array_map(fn (string $field): string => CompanyProfileFields::LABELS[$field] ?? $field, $fields);
    }

    private function alertKey(Client $client): string
    {
        return 'client_profile:'.$client->id;
    }

    private function closeAlert(Client $client, User $actor, string $note): void
    {
        $alert = Alert::query()->where('dedupe_key', $this->alertKey($client))->open()->first();

        if ($alert !== null) {
            $this->alerts->resolve($alert, $actor, $note);
        }
    }
}
