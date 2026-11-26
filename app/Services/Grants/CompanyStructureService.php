<?php

namespace App\Services\Grants;

use App\Models\Client;
use App\Models\ClientParticipation;
use App\Models\ClientPerson;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * La struttura societaria: chi comanda, chi possiede, e con quali documenti.
 *
 * Due domande a cui questo servizio risponde, e una a cui si rifiuta di
 * rispondere.
 *
 * **Chi ha il documento scaduto.** I documenti d'identità di amministratore e
 * soci sono obbligatori in quasi ogni bando. Scaduto uno, la domanda si ferma
 * — e ci si accorge il giorno della presentazione, quando rifarlo richiede
 * settimane.
 *
 * **Quanto è completa la struttura.** Una partecipazione registrata ma non
 * collegata a un'anagrafica documenta il legame e non alimenta nessun calcolo:
 * la differenza fra «lo sappiamo» e «lo possiamo calcolare» va detta, perché
 * una riga in pagina fa credere che se ne sia tenuto conto.
 *
 * **Quello a cui si rifiuta di rispondere**: se l'impresa sia autonoma,
 * associata o collegata, e quali siano i dati aggregati. Le soglie sono
 * [DA VALIDARE] e la classificazione non dipende solo dalla percentuale.
 * Qui si misura la *prontezza* al calcolo, non il risultato.
 */
class CompanyStructureService
{
    /** Giorni di preavviso sulla scadenza di un documento d'identità. */
    public const IDENTITY_WARNING_DAYS = 60;

    // ------------------------------------------------------------------
    // Persone
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $data
     */
    public function storePerson(Client $client, array $data, User $actor): ClientPerson
    {
        return DB::transaction(function () use ($client, $data, $actor): ClientPerson {
            $person = new ClientPerson($this->personAttributes($data));
            $person->client_id = $client->id;
            $person->tenant_id = $client->tenant_id;
            $person->created_by = $actor->id;
            $person->updated_by = $actor->id;
            $person->save();

            return $person;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updatePerson(ClientPerson $person, array $data, User $actor): ClientPerson
    {
        $person->fill($this->personAttributes($data));
        $person->updated_by = $actor->id;
        $person->save();

        return $person->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function personAttributes(array $data): array
    {
        $attributes = [
            'full_name' => trim((string) $data['full_name']),
            'fiscal_code' => $this->upperOrNull($data['fiscal_code'] ?? null),
            'birth_date' => $data['birth_date'] ?? null,
            'birth_place' => $data['birth_place'] ?? null,
            'is_legal_representative' => (bool) ($data['is_legal_representative'] ?? false),
            'is_administrator' => (bool) ($data['is_administrator'] ?? false),
            'is_shareholder' => (bool) ($data['is_shareholder'] ?? false),
            'role_title' => $data['role_title'] ?? null,
            'appointed_at' => $data['appointed_at'] ?? null,
            'identity_document_type' => $data['identity_document_type'] ?? null,
            'identity_document_number' => $data['identity_document_number'] ?? null,
            'identity_document_expires_at' => $data['identity_document_expires_at'] ?? null,
            'identity_document_id' => $data['identity_document_id'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'notes' => $data['notes'] ?? null,
            'source' => $data['source'] ?? ClientPerson::SOURCE_MANUAL,
            'source_document_id' => $data['source_document_id'] ?? null,
        ];

        /*
         * La quota si registra solo per i soci.
         *
         * Lasciarla su un amministratore non socio produrrebbe una percentuale
         * che non somma con le altre, e il totale delle quote è il controllo
         * più immediato che si ha su questi dati.
         */
        $attributes['ownership_percent'] = $attributes['is_shareholder']
            ? $this->toPercent($data['ownership_percent'] ?? null)
            : null;

        return $attributes;
    }

    // ------------------------------------------------------------------
    // Partecipazioni
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $data
     */
    public function storeParticipation(Client $client, array $data, User $actor): ClientParticipation
    {
        $participatedId = $data['participated_client_id'] ?? null;

        /*
         * Una società non partecipa se stessa.
         *
         * Senza questo controllo, il giorno in cui il calcolo aggregato
         * esisterà sommerebbe l'azienda a se stessa: un fatturato doppio, una
         * classe dimensionale sbagliata, e nessun errore a video.
         */
        if (filled($participatedId) && (int) $participatedId === (int) $client->id) {
            throw new RuntimeException('Un\'azienda non può partecipare se stessa.');
        }

        return DB::transaction(function () use ($client, $data, $actor, $participatedId): ClientParticipation {
            $participation = new ClientParticipation($this->participationAttributes($data));
            $participation->owner_client_id = $client->id;
            $participation->participated_client_id = filled($participatedId) ? (int) $participatedId : null;
            $participation->tenant_id = $client->tenant_id;
            $participation->created_by = $actor->id;
            $participation->updated_by = $actor->id;
            $participation->save();

            return $participation;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function participationAttributes(array $data): array
    {
        return [
            'participated_name' => trim((string) $data['participated_name']),
            'participated_vat_number' => $this->upperOrNull($data['participated_vat_number'] ?? null),
            'ownership_percent' => $this->toPercent($data['ownership_percent'] ?? null) ?? 0.0,

            /*
             * Il verso, i voti, l'ente pubblico e l'investitore escluso.
             *
             * Sono i quattro dati che servono ad aggregare associate e
             * collegate. `direction` cade su «out» perché è il verso di tutte
             * le righe scritte prima che il campo esistesse: erano le sole
             * registrabili.
             *
             * `voting_percent` resta NULLO quando non è dichiarato: non si
             * assume che i voti seguano le quote. Spesso è vero, non sempre, e
             * assumerlo farebbe sembrare verificata una classificazione che
             * non lo è.
             */
            'direction' => $data['direction'] ?? ClientParticipation::DIRECTION_OUT,
            'voting_percent' => $this->toPercent($data['voting_percent'] ?? null),
            'is_public_entity' => (bool) ($data['is_public_entity'] ?? false),
            'investor_exception' => $data['investor_exception'] ?? null,

            'relation_type' => $data['relation_type'] ?? null,
            'has_control' => array_key_exists('has_control', $data) && $data['has_control'] !== null
                ? (bool) $data['has_control']
                : null,
            'source' => $data['source'] ?? ClientParticipation::SOURCE_MANUAL,
            'source_document_id' => $data['source_document_id'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];
    }

    // ------------------------------------------------------------------
    // Lettura
    // ------------------------------------------------------------------

    /**
     * La struttura dell'azienda, pronta per l'interfaccia.
     *
     * @return array<string, mixed>
     */
    public function summary(Client $client, ?Carbon $reference = null): array
    {
        $reference ??= Carbon::today();

        $persone = $client->people()
            ->with(['identityDocument:id,title', 'sourceDocument:id,title'])
            ->orderByDesc('is_legal_representative')
            ->orderByDesc('is_administrator')
            ->orderBy('full_name')
            ->get();

        $partecipazioni = $client->participations()
            ->with(['participated:id,company_name,company_size', 'sourceDocument:id,title'])
            ->orderByDesc('ownership_percent')
            ->get();

        $partecipanti = $client->participatedBy()
            ->with('owner:id,company_name')
            ->orderByDesc('ownership_percent')
            ->get();

        return [
            'people' => $persone->map(fn (ClientPerson $p): array => [
                'id' => $p->id,
                'full_name' => $p->full_name,
                'fiscal_code' => $p->fiscal_code,
                'roles_label' => $p->rolesLabel(),
                'is_legal_representative' => $p->is_legal_representative,
                'is_administrator' => $p->is_administrator,
                'is_shareholder' => $p->is_shareholder,
                'role_title' => $p->role_title,
                'ownership_percent' => $p->ownership_percent,
                'identity_document_type' => $p->identity_document_type,
                'identity_document_type_label' => ClientPerson::DOCUMENT_TYPES[$p->identity_document_type] ?? null,
                'identity_document_number' => $p->identity_document_number,
                'identity_document_expires_at' => $p->identity_document_expires_at?->toDateString(),
                'identity_document_id' => $p->identity_document_id,
                'identity_document_title' => $p->identityDocument?->title,
                'identity_expired' => $p->identityDocumentExpired($reference),
                'identity_expiring' => $p->identityDocumentExpiringWithin(self::IDENTITY_WARNING_DAYS, $reference),
                'identity_missing' => $p->identity_document_expires_at === null,
                'email' => $p->email,
                'phone' => $p->phone,
                'notes' => $p->notes,
                'source' => $p->source,
                'source_document_title' => $p->sourceDocument?->title,
            ])->values()->all(),

            'participations' => $partecipazioni->map(fn (ClientParticipation $p): array => [
                'id' => $p->id,
                'participated_client_id' => $p->participated_client_id,
                'participated_name' => $p->participated->company_name ?? $p->participated_name,
                'declared_name' => $p->participated_name,
                'participated_vat_number' => $p->participated_vat_number,
                'ownership_percent' => $p->ownership_percent,

                // I quattro dati che servono ad aggregare.
                'direction' => $p->direction,
                'voting_percent' => $p->voting_percent,
                'effective_percent' => $p->effectivePercent(),
                'is_public_entity' => $p->is_public_entity,
                'investor_exception' => $p->investor_exception,
                'investor_exception_label' => $p->investorExceptionLabel(),

                'relation_type' => $p->relation_type,
                'relation_label' => $p->relationLabel(),
                'has_control' => $p->has_control,
                'is_linked' => $p->isLinked(),
                'source' => $p->source,
                'source_document_title' => $p->sourceDocument?->title,
                'notes' => $p->notes,
            ])->values()->all(),

            'participated_by' => $partecipanti->map(fn (ClientParticipation $p): array => [
                'id' => $p->id,
                'owner_client_id' => $p->owner_client_id,
                'owner_name' => $p->owner->company_name ?? '—',
                'ownership_percent' => $p->ownership_percent,
                'relation_label' => $p->relationLabel(),
            ])->values()->all(),

            'identity' => $this->identityStatus($persone, $reference),
            'shareholding' => $this->shareholdingStatus($persone),
            'aggregation' => $this->aggregationReadiness($partecipazioni, $partecipanti),
            'document_types' => ClientPerson::DOCUMENT_TYPES,
            'relation_types' => ClientParticipation::RELATION_TYPES,
            'identity_warning_days' => self::IDENTITY_WARNING_DAYS,
        ];
    }

    /**
     * Documenti d'identità: scaduti, in scadenza, mancanti.
     *
     * @param  Collection<int, ClientPerson>  $persone
     * @return array<string, mixed>
     */
    private function identityStatus($persone, Carbon $reference): array
    {
        $daDocumentare = $persone->filter(
            fn (ClientPerson $p): bool => $p->is_administrator
                || $p->is_legal_representative
                || $p->is_shareholder
        );

        $scaduti = $daDocumentare->filter(fn (ClientPerson $p): bool => $p->identityDocumentExpired($reference));
        $inScadenza = $daDocumentare->filter(
            fn (ClientPerson $p): bool => $p->identityDocumentExpiringWithin(self::IDENTITY_WARNING_DAYS, $reference)
        );
        $mancanti = $daDocumentare->filter(fn (ClientPerson $p): bool => $p->identity_document_expires_at === null);

        return [
            'required_count' => $daDocumentare->count(),
            'expired' => $scaduti->pluck('full_name')->values()->all(),
            'expiring' => $inScadenza->pluck('full_name')->values()->all(),

            /*
             * «Manca la scadenza» è una segnalazione a parte da «è scaduto».
             *
             * Confonderle produce il peggiore dei due errori: un documento di
             * cui non sappiamo niente trattato come valido.
             */
            'missing' => $mancanti->pluck('full_name')->values()->all(),
        ];
    }

    /**
     * Il totale delle quote dei soci persona fisica più le società socie.
     *
     * @param  Collection<int, ClientPerson>  $persone
     * @return array<string, mixed>
     */
    private function shareholdingStatus($persone): array
    {
        $soci = $persone->filter(fn (ClientPerson $p): bool => $p->is_shareholder);
        $totale = (float) $soci->sum(fn (ClientPerson $p): float => (float) ($p->ownership_percent ?? 0));

        return [
            'people_count' => $soci->count(),
            'people_percent' => round($totale, 4),

            /*
             * Il totale non deve per forza fare 100: le società socie stanno
             * in un'altra tabella e una compagine può essere incompleta. Si
             * mostra il numero e si lascia giudicare — un avviso automatico
             * «non fa 100» sarebbe sbagliato più spesso di quanto sia utile.
             */
            'note' => 'Somma delle sole quote dei soci persona fisica. Le società socie '
                .'si registrano come partecipazioni sull\'azienda che partecipa.',
        ];
    }

    /**
     * Quanto si è pronti al dimensionamento aggregato.
     *
     * Non calcola niente: dice che cosa manca per poterlo calcolare quando la
     * regola sarà validata.
     *
     * @param  Collection<int, ClientParticipation>  $partecipazioni
     * @param  Collection<int, ClientParticipation>  $partecipanti
     * @return array<string, mixed>
     */
    private function aggregationReadiness($partecipazioni, $partecipanti): array
    {
        $nonCollegate = $partecipazioni->filter(fn (ClientParticipation $p): bool => ! $p->isLinked());
        $senzaClasse = $partecipazioni->filter(fn (ClientParticipation $p): bool => blank($p->relation_type));

        return [
            'participations_count' => $partecipazioni->count(),
            'participated_by_count' => $partecipanti->count(),
            'unlinked_count' => $nonCollegate->count(),
            'unlinked_names' => $nonCollegate->pluck('participated_name')->values()->all(),
            'unclassified_count' => $senzaClasse->count(),

            /*
             * Il messaggio è la parte utile.
             *
             * Una partecipazione registrata fa credere che se ne sia tenuto
             * conto nel dimensionamento. Non è così, e dirlo qui è l'unico
             * modo perché chi guarda la scheda lo sappia.
             */
            'notice' => 'Il dimensionamento d\'impresa è calcolato sui soli dati di questa '
                .'azienda. I dati di associate e collegate NON vengono aggregati: le regole '
                .'di aggregazione sono in corso di validazione. Queste righe servono a '
                .'documentare la struttura e a preparare quel calcolo.',
        ];
    }

    private function upperOrNull(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : mb_strtoupper($value);
    }

    /**
     * Una percentuale, accettando sia «25,5» sia «25.5».
     */
    private function toPercent(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return round((float) $value, 4);
        }

        $normalized = str_replace([' ', '%'], '', (string) $value);
        $normalized = str_replace(',', '.', $normalized);

        return is_numeric($normalized) ? round((float) $normalized, 4) : null;
    }
}
