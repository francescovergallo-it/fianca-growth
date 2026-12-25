<?php

namespace App\Policies;

use App\Models\ClientDocument;
use App\Models\User;

/**
 * Negazione di default. L'admin passa da Gate::before.
 *
 * Il documento segue la visibilità dell'azienda a cui appartiene.
 *
 * Per il cliente c'è un'asimmetria voluta: può CARICARE e SCARICARE i propri
 * documenti, ma non verificarli né eliminarli. La verifica è il momento in cui
 * lo studio si assume la responsabilità che il documento sia quello giusto, e
 * non può essere un'autocertificazione.
 *
 * Il cliente NON raggiunge questa policy dalle rotte interne
 * `/clients/{client}/documenti`, riservate allo staff come ogni pagina
 * interna: i permessi che lo riguardano servono all'Area Cliente, che userà
 * rotte proprie e lo stesso service.
 */
class ClientDocumentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff() || $user->isClientUser();
    }

    public function view(User $user, ClientDocument $document): bool
    {
        return $this->belongsToVisibleClient($user, $document->client_id);
    }

    /**
     * Scaricare un documento è l'azione più sensibile dell'archivio: ci sono
     * documenti d'identità e bilanci. Ogni download viene registrato.
     *
     * Identità, centrale rischi ed estratti conto li apre solo chi lavora
     * sull'azienda: chi può soltanto vedere sa che ci sono, e basta. Il
     * cliente apre sempre i suoi.
     */
    public function download(User $user, ClientDocument $document): bool
    {
        return $this->view($user, $document)
            && ($user->isClientUser() || $user->canWrite() || $document->documentType?->isReserved() !== true);
    }

    public function verify(User $user, ClientDocument $document): bool
    {
        return $user->canWrite() && $this->belongsToVisibleClient($user, $document->client_id);
    }

    public function delete(User $user, ClientDocument $document): bool
    {
        return $user->canWrite() && $this->belongsToVisibleClient($user, $document->client_id);
    }

    private function belongsToVisibleClient(User $user, int $clientId): bool
    {
        if ($user->isClientUser()) {
            return $user->client_id !== null && (int) $user->client_id === $clientId;
        }

        if (! $user->isStaff()) {
            return false;
        }

        $visible = $user->visibleClientIds();

        // null = nessun limite (admin).
        if ($visible === null) {
            return true;
        }

        return in_array($clientId, array_map('intval', $visible), true);
    }
}
