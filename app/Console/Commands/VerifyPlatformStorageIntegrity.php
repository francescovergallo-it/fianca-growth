<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Controllo del mattino su cartelle e credenziali.
 *
 * Fallisce solo se qualcosa che si usa non funziona: un allarme che suona ogni
 * giorno per una cosa normale insegna a non guardare gli allarmi.
 *
 * Le impostazioni si leggono con `config()` e mai con `env()`: in produzione la
 * configurazione è in cache ed `env()` restituisce sempre vuoto.
 */
#[Signature('app:verify-platform-storage-integrity')]
#[Description('Verifica la cartella dei documenti e le credenziali in uso')]
class VerifyPlatformStorageIntegrity extends Command
{
    public function handle(): int
    {
        $this->line(sprintf(
            'Controllo integrita storage/configurazione %s...',
            config('fianca.product.name')
        ));

        $errors = array_values(array_filter([
            $this->documentsProblem(),
            $this->driveProblem(),
            $this->leakedCredentialProblem(),
        ]));

        if ($errors !== []) {
            $this->newLine();
            $this->error('ERRORI BLOCCANTI:');
            foreach ($errors as $error) {
                $this->line('- '.$error);
            }

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Verifica completata: configurazione coerente.');

        return self::SUCCESS;
    }

    /**
     * La cartella in cui finiscono i documenti dei clienti.
     */
    private function documentsProblem(): ?string
    {
        $disk = (string) config('finanza.documents.disk', 'local');

        // Un disco remoto non è una cartella: qui non c'è niente da guardare.
        if (config("filesystems.disks.{$disk}.driver") !== 'local') {
            return null;
        }

        $root = (string) config("filesystems.disks.{$disk}.root");

        if (! is_dir($root)) {
            return "Documenti: cartella mancante ({$root})";
        }

        if (! is_writable($root)) {
            return "Documenti: cartella non scrivibile ({$root})";
        }

        $this->info('OK - Cartella dei documenti');

        return null;
    }

    /**
     * Google Drive è facoltativo. È in uso quando si è detto DOVE lavorare: il
     * percorso della chiave da solo non basta, arriva già scritto in
     * `.env.example`.
     */
    private function driveProblem(): ?string
    {
        $inUse = filled(config('services.google_drive.shared_drive_id'))
            || filled(config('services.google_drive.impersonated_user'))
            || filled(config('services.google_drive.browser_root_folder_id'));

        if (! $inUse) {
            $this->line('Google Drive non è collegato: controllo saltato.');

            return null;
        }

        $credentials = (string) config('services.google_drive.service_account_credentials');

        if ($credentials === '') {
            return 'Google Drive: manca il percorso della chiave (GOOGLE_DRIVE_SERVICE_ACCOUNT_CREDENTIALS)';
        }

        // Stessa lettura di GoogleDriveUploader: assoluto, oppure dal progetto.
        $path = str_starts_with($credentials, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $credentials) === 1
                ? $credentials
                : base_path($credentials);

        if (! is_readable($path)) {
            return "Google Drive: file della chiave mancante o non leggibile ({$path})";
        }

        $this->info('OK - Google Drive');

        return null;
    }

    /**
     * Prima stava nella cartella sopra il progetto; dal 29/11/2026 quella
     * cartella e' il progetto stesso, e il file finirebbe in storage/.
     */
    private function leakedCredentialProblem(): ?string
    {
        $path = storage_path('app/pan4a/google-service-account.json.json');

        return file_exists($path)
            ? 'Trovata la vecchia credenziale sensibile (va spostata o cancellata): '.$path
            : null;
    }
}
