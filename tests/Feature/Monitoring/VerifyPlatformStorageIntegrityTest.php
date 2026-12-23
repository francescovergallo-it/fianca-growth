<?php

namespace Tests\Feature\Monitoring;

use Tests\TestCase;

/**
 * Il controllo del mattino suona solo quando c'è qualcosa da sistemare.
 */
class VerifyPlatformStorageIntegrityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'finanza.documents.disk' => 'local',
            'filesystems.disks.local.driver' => 'local',
            'filesystems.disks.local.root' => sys_get_temp_dir(),
            'services.google_drive.shared_drive_id' => null,
            'services.google_drive.impersonated_user' => null,
            'services.google_drive.browser_root_folder_id' => null,
            // Il valore di .env.example, con il file che non c'è.
            'services.google_drive.service_account_credentials' => 'storage/app/private/google/non-esiste.json',
        ]);
    }

    public function test_senza_google_drive_non_e_un_errore(): void
    {
        $this->artisan('app:verify-platform-storage-integrity')
            ->expectsOutputToContain('Google Drive non è collegato')
            ->assertSuccessful();
    }

    public function test_drive_in_uso_senza_la_chiave_si_segnala(): void
    {
        foreach (['shared_drive_id', 'impersonated_user', 'browser_root_folder_id'] as $campo) {
            config(["services.google_drive.{$campo}" => 'valore']);

            $this->artisan('app:verify-platform-storage-integrity')
                ->expectsOutputToContain('file della chiave mancante')
                ->assertFailed();

            config(["services.google_drive.{$campo}" => null]);
        }

        config([
            'services.google_drive.shared_drive_id' => 'valore',
            'services.google_drive.service_account_credentials' => null,
        ]);

        $this->artisan('app:verify-platform-storage-integrity')
            ->expectsOutputToContain('manca il percorso della chiave')
            ->assertFailed();
    }

    public function test_drive_in_uso_con_la_chiave_va_bene(): void
    {
        foreach (['composer.json', base_path('composer.json')] as $percorso) {
            config([
                'services.google_drive.shared_drive_id' => 'valore',
                'services.google_drive.service_account_credentials' => $percorso,
            ]);

            $this->artisan('app:verify-platform-storage-integrity')
                ->expectsOutputToContain('OK - Google Drive')
                ->assertSuccessful();
        }
    }

    public function test_senza_la_cartella_dei_documenti_si_segnala(): void
    {
        config(['filesystems.disks.local.root' => sys_get_temp_dir().'/cartella-che-non-esiste']);

        $this->artisan('app:verify-platform-storage-integrity')
            ->expectsOutputToContain('Documenti: cartella mancante')
            ->assertFailed();
    }
}
