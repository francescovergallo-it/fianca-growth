<?php

namespace App\Listeners;

use App\Enums\AuditAction;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;

/**
 * Registra in audit_logs accessi riusciti, falliti, uscite e reimpostazioni
 * di password. Gli eventi arrivano da Laravel: non serve toccare i
 * controller di autenticazione.
 */
class RecordAuthenticationAudit
{
    public function __construct(private AuditLogger $audit) {}

    public function handleLogin(Login $event): void
    {
        $user = $event->user instanceof User ? $event->user : null;

        $this->audit->logAuth(AuditAction::LoginSucceeded, $user);
    }

    public function handleLogout(Logout $event): void
    {
        $user = $event->user instanceof User ? $event->user : null;

        $this->audit->logAuth(AuditAction::Logout, $user);
    }

    public function handleFailed(Failed $event): void
    {
        // La password non va mai registrata: solo l'email tentata.
        $email = $event->credentials['email'] ?? null;

        $this->audit->logAuth(
            AuditAction::LoginFailed,
            $event->user instanceof User ? $event->user : null,
            is_string($email) ? $email : null,
        );
    }

    public function handleLockout(Lockout $event): void
    {
        $email = $event->request->input('email');

        $this->audit->log(
            action: AuditAction::LoginFailed,
            meta: ['reason' => 'troppi tentativi, accesso temporaneamente bloccato'],
            actorEmail: is_string($email) ? $email : null,
        );
    }

    public function handlePasswordReset(PasswordReset $event): void
    {
        $user = $event->user instanceof User ? $event->user : null;

        $this->audit->logAuth(AuditAction::PasswordReset, $user);
    }
}
