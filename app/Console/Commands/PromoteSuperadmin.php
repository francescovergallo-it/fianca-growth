<?php

namespace App\Console\Commands;

use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Nomina un superamministratore da riga di comando.
 *
 * Esiste perché il ruolo superadmin è assegnabile **solo da un superadmin**, e
 * questo è il modo giusto per impedire a un amministratore di studio di
 * darselo. Però con quella regola sola il primo superadmin non esisterebbe
 * mai: una porta chiusa dall'interno e senza chiave fuori.
 *
 * Serve l'accesso al server, che è la barriera giusta per un'operazione che
 * dà visibilità su **tutti** gli studi. Stesso principio di
 * `fianca:disable-2fa`: le cose che aggirano un controllo si fanno dove si
 * arriva solo con le credenziali della macchina.
 *
 * Ogni nomina e ogni revoca finiscono nel registro azioni.
 */
#[Signature('fianca:promote-superadmin {email : Email dell\'utente} {--revoke : Riporta l\'utente ad amministratore di studio}')]
#[Description('Nomina (o revoca) un superamministratore: accesso a tutti gli studi')]
class PromoteSuperadmin extends Command
{
    public function handle(AuditLogger $audit): int
    {
        $email = (string) $this->argument('email');
        $revoca = (bool) $this->option('revoke');

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("Nessun utente con email {$email}.");

            return self::FAILURE;
        }

        $precedente = $user->role;
        $nuovo = $revoca ? UserRole::Admin : UserRole::Superadmin;

        if ($precedente === $nuovo) {
            $this->info(sprintf('%s è già %s: niente da fare.', $email, $nuovo->label()));

            return self::SUCCESS;
        }

        /*
         * Non si revoca l'ultimo superadmin.
         *
         * Senza questo controllo si può restare senza nessuno che possa
         * nominarne un altro dall'interfaccia: si rientrerebbe solo da qui, e
         * chi scopre il problema potrebbe non avere accesso al server.
         */
        if ($revoca && $precedente === UserRole::Superadmin) {
            $altri = User::query()
                ->where('role', UserRole::Superadmin->value)
                ->whereKeyNot($user->id)
                ->count();

            if ($altri === 0) {
                $this->error(
                    'È l\'ultimo superamministratore: revocarlo lascerebbe la piattaforma '
                    .'senza nessuno che possa nominarne un altro dall\'interfaccia. '
                    .'Nominane prima un secondo.'
                );

                return self::FAILURE;
            }
        }

        $this->warn(sprintf(
            'Stai cambiando il ruolo di %s (%s) da %s a %s.',
            $user->name,
            $user->email,
            $precedente?->label() ?? 'nessun ruolo',
            $nuovo->label()
        ));

        if (! $revoca) {
            $this->line(
                'Il superamministratore vede i dati di TUTTI gli studi, non solo del suo.'
            );
        }

        if (! $this->confirm('Procedo?', false)) {
            $this->info('Annullato.');

            return self::SUCCESS;
        }

        $user->update(['role' => $nuovo]);

        // `actor: null`: da riga di comando non c'è un utente autenticato, e
        // attribuire la nomina all'utente stesso falserebbe il registro.
        $audit->log(
            action: AuditAction::UserRoleChanged,
            subject: $user,
            meta: [
                'from' => $precedente?->value,
                'to' => $nuovo->value,
                'via' => 'artisan fianca:promote-superadmin',
            ],
            actor: null,
            actorEmail: null,
        );

        $this->info(sprintf('%s è ora %s. Registrato nel registro azioni.', $email, $nuovo->label()));

        if ($nuovo->requiresTwoFactor() && ! $user->hasTwoFactorEnabled()) {
            $this->line(
                'Il ruolo richiede il secondo fattore: al prossimo accesso gli verrà '
                .'chiesto di configurarlo prima di poter lavorare.'
            );
        }

        return self::SUCCESS;
    }
}
