<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Users\TwoFactorService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Sblocca un utente che ha perso telefono e codici di recupero.
 *
 * Esiste perché senza di esso il secondo fattore obbligatorio ha un modo
 * concreto di chiudere fuori **l'unico admin**: perso il telefono e finiti i
 * codici di recupero, nessuno può sbloccarlo dall'interfaccia, perché per
 * entrare nell'interfaccia serve il secondo fattore.
 *
 * Gli altri utenti si sbloccano dal pannello Utenti; questo comando serve
 * all'admin stesso, e richiede accesso al server — che è la barriera giusta
 * per un'operazione che abbassa una difesa.
 *
 * Ogni sblocco finisce nel registro azioni, marcato come sensibile.
 */
#[Signature('fianca:disable-2fa {email : Email dell\'utente da sbloccare}')]
#[Description('Disattiva il secondo fattore di un utente che ha perso telefono e codici di recupero')]
class DisableTwoFactor extends Command
{
    public function handle(TwoFactorService $twoFactor): int
    {
        $email = (string) $this->argument('email');

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("Nessun utente con email {$email}.");

            return self::FAILURE;
        }

        if (! $user->hasTwoFactorEnabled() && blank($user->two_factor_secret)) {
            $this->info("Il secondo fattore non è attivo per {$email}: niente da fare.");

            return self::SUCCESS;
        }

        $this->warn(sprintf(
            'Stai disattivando il secondo fattore di %s (%s, ruolo %s).',
            $user->name,
            $user->email,
            $user->role->value ?? 'nessuno'
        ));

        if ($user->mustUseTwoFactor()) {
            $this->line(
                'Il suo ruolo lo richiede: al prossimo accesso gli verrà chiesto di '
                .'riconfigurarlo prima di poter lavorare.'
            );
        }

        if (! $this->confirm('Procedo?', false)) {
            $this->info('Annullato.');

            return self::SUCCESS;
        }

        // `actor: null` → il service registra lo sblocco come fatto dal
        // sistema, non dall'utente stesso: da riga di comando non c'è un
        // utente autenticato, e attribuirlo a lui falserebbe il registro.
        $twoFactor->disable($user, null);

        $this->info("Secondo fattore disattivato per {$email}. Registrato nel registro azioni.");

        return self::SUCCESS;
    }
}
