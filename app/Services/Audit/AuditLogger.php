<?php

namespace App\Services\Audit;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Scrittura del registro delle azioni.
 *
 * Due regole:
 * 1. in `meta` non entrano contenuti sensibili (testi di documenti, chiavi,
 *    dati personali): solo riferimenti utili a ricostruire l'accaduto;
 * 2. un errore nella scrittura dell'audit non deve mai fare fallire
 *    l'operazione dell'utente: viene registrato nel log e si prosegue.
 */
class AuditLogger
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function log(
        AuditAction $action,
        ?Model $subject = null,
        array $meta = [],
        ?User $actor = null,
        ?int $clientId = null,
        ?string $actorEmail = null,
    ): ?AuditLog {
        try {
            return $this->write($action, $subject, $meta, $actor, $clientId, $actorEmail);
        } catch (Throwable $exception) {
            Log::warning('[Audit] Registrazione non riuscita.', [
                'action' => $action->value,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Accesso riuscito, fallito o uscita.
     */
    public function logAuth(AuditAction $action, ?User $user, ?string $email = null): ?AuditLog
    {
        return $this->log(
            action: $action,
            subject: $user,
            actor: $user,
            actorEmail: $email ?? $user?->email,
        );
    }

    /**
     * Download o upload di un documento. Si registra il nome del file, non
     * il contenuto.
     */
    public function logDocument(
        AuditAction $action,
        ?Model $subject,
        string $filename,
        ?int $clientId = null,
        ?User $actor = null,
    ): ?AuditLog {
        return $this->log(
            action: $action,
            subject: $subject,
            meta: ['filename' => $filename],
            actor: $actor,
            clientId: $clientId,
        );
    }

    /**
     * Export: tipo, formato e quante righe sono uscite.
     *
     * @param  array<string, mixed>  $meta
     */
    public function logExport(string $what, string $format, array $meta = [], ?User $actor = null): ?AuditLog
    {
        return $this->log(
            action: AuditAction::ExportGenerated,
            meta: ['what' => $what, 'format' => $format, ...$meta],
            actor: $actor,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function write(
        AuditAction $action,
        ?Model $subject,
        array $meta,
        ?User $actor,
        ?int $clientId,
        ?string $actorEmail,
    ): ?AuditLog {
        // Durante le migration iniziali la tabella può non esistere ancora.
        if (! Schema::hasTable('audit_logs')) {
            return null;
        }

        $actor ??= auth()->user();
        $request = request();

        return AuditLog::create([
            'action' => $action,
            'user_id' => $actor?->id,
            'actor_email' => $actorEmail ?? $actor?->email,
            'subject_type' => $subject === null ? null : $subject::class,
            'subject_id' => $subject?->getKey(),
            'client_id' => $clientId ?? $this->resolveClientId($subject),
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            'meta' => $meta === [] ? null : $meta,
        ]);
    }

    /**
     * Ricava il cliente dal soggetto, quando è deducibile: così il registro
     * si può filtrare per azienda senza passarlo a mano ogni volta.
     */
    private function resolveClientId(?Model $subject): ?int
    {
        return match (true) {
            $subject instanceof Client => (int) $subject->id,
            $subject instanceof Project => (int) $subject->client_id,
            $subject instanceof User => $subject->client_id === null ? null : (int) $subject->client_id,
            default => null,
        };
    }
}
