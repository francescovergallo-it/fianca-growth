<?php

namespace App\Services\Work;

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\GrantApplication;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\Alerts\AlertEngine;
use Illuminate\Support\Carbon;

/**
 * Gli avvisi «questa pratica è anche tua», per chi ci lavora.
 *
 * Riusa gli Avvisi (niente infrastruttura nuova). Un filo solo per persona e
 * pratica: la stessa dedupe_key copre sia la responsabilità sia le lavorazioni,
 * così chi è responsabile e ha anche tre attività non si trova quattro avvisi
 * che dicono la stessa cosa. Nessuna email (per ora): solo l'Avviso e il
 * numero accanto alla voce «Avvisi».
 *
 * Gli avvisi a evento non li tocca il comando giornaliero (closeResolved lavora
 * solo sui tipi schedulati): la chiusura è esplicita, qui — quando la persona
 * non ha più nulla da seguire, o quando la pratica si chiude.
 */
class WorkAssignmentAlerts
{
    public function __construct(private readonly AlertEngine $alerts) {}

    /**
     * Allinea il filo di una persona su una pratica: lo apre se ha qualcosa da
     * seguire (una lavorazione aperta o la responsabilità), lo chiude se no.
     *
     * $actor è chi ha fatto l'azione: se uno assegna a sé stesso non gli
     * serve un avviso di ciò che ha appena fatto, quindi non ne nasce uno nuovo
     * (ma uno che aveva già resta, e si aggiorna).
     */
    public function sync(GrantApplication $application, ?User $person, ?User $actor = null): void
    {
        if ($person === null) {
            return;
        }

        // Pratica in uno stato terminale (chiusa, archiviata, rinunciata, non
        // ammessa): non c'è più lavoro da seguire. Anche se la persona risulta
        // ancora coinvolta (responsabile, o un'attività completata a posteriori
        // da un admin), il filo si chiude e non si riapre.
        if ($application->status->isTerminal()) {
            $this->close($application->id, (int) $person->id);

            return;
        }

        if ($this->isInvolved($application, $person)) {
            $selfAction = $actor !== null && (int) $actor->id === (int) $person->id;

            if ($selfAction && ! $this->hasOpenThread($application->id, (int) $person->id)) {
                return;
            }

            $this->open($application, $person);

            return;
        }

        $this->close($application->id, (int) $person->id);
    }

    /**
     * Chiude tutti i fili di una pratica: serve quando la pratica viene chiusa,
     * archiviata, rinunciata o eliminata — non c'è più niente da seguire.
     */
    public function closeAll(GrantApplication $application): void
    {
        $this->baseQuery()
            ->where('grant_application_id', $application->id)
            ->update($this->resolution('Pratica chiusa: gli avvisi di lavoro si chiudono con lei.'));
    }

    private function isInvolved(GrantApplication $application, User $person): bool
    {
        if ((int) $application->owner_user_id === (int) $person->id) {
            return true;
        }

        return $this->openItems($application->id, (int) $person->id)->exists();
    }

    private function open(GrantApplication $application, User $person): void
    {
        $this->alerts->raise(
            AlertType::WorkAssigned,
            $this->dedupeKey($application->id, (int) $person->id),
            (int) $application->client_id,
            $this->message($application, $person),
            [
                'tenant_id' => $application->tenant_id ?? 'default',
                'grant_application_id' => $application->id,
                'assigned_to' => $person->id,
                // Mai al cliente: è lavoro interno dello studio.
                'client_message' => null,
            ],
        );
    }

    private function close(int $applicationId, int $userId): void
    {
        $this->baseQuery()
            ->where('dedupe_key', $this->dedupeKey($applicationId, $userId))
            ->update($this->resolution('Non c\'è più nulla da seguire su questa pratica.'));
    }

    private function message(GrantApplication $application, User $person): string
    {
        $code = $application->code ?: 'senza codice';
        $isOwner = (int) $application->owner_user_id === (int) $person->id;
        $open = $this->openItems($application->id, (int) $person->id)->count();

        if ($isOwner && $open > 0) {
            return "Sei responsabile della pratica {$code} e hai "
                .$this->conteggio($open).' da seguire.';
        }

        if ($isOwner) {
            return "Sei responsabile della pratica {$code}.";
        }

        return 'Hai '.$this->conteggio($open)." da seguire sulla pratica {$code}.";
    }

    private function conteggio(int $open): string
    {
        return $open === 1 ? 'una lavorazione' : "{$open} lavorazioni";
    }

    /**
     * Le lavorazioni ancora da fare di una persona su una pratica: fatte o
     * annullate non contano.
     */
    private function openItems(int $applicationId, int $userId)
    {
        return WorkItem::query()
            ->where('grant_application_id', $applicationId)
            ->where('assigned_to', $userId)
            ->whereNotIn('status', [WorkItem::STATUS_DONE, WorkItem::STATUS_CANCELLED]);
    }

    private function hasOpenThread(int $applicationId, int $userId): bool
    {
        return $this->baseQuery()
            ->where('dedupe_key', $this->dedupeKey($applicationId, $userId))
            ->exists();
    }

    private function baseQuery()
    {
        return Alert::query()
            ->where('type', AlertType::WorkAssigned->value)
            ->open();
    }

    /**
     * @return array<string, mixed>
     */
    private function resolution(string $note): array
    {
        return [
            'status' => Alert::STATUS_RESOLVED,
            'resolution_note' => $note.' Chiuso automaticamente.',
            'resolved_at' => Carbon::now(),
        ];
    }

    private function dedupeKey(int $applicationId, int $userId): string
    {
        // Un filo per persona+pratica: non per singola lavorazione.
        return "work_assigned:app:{$applicationId}:user:{$userId}";
    }
}
