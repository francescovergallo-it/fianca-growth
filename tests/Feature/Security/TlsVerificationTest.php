<?php

namespace Tests\Feature\Security;

use App\Support\TlsVerification;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class TlsVerificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        TlsVerification::resetWarnings();
        config(['fianca.ca_bundle' => null]);
    }

    public function test_senza_configurazione_la_verifica_e_attiva(): void
    {
        config(['services.gemini.ssl_verify' => null]);
        $this->assertTrue(TlsVerification::for('gemini'));

        config(['services.gemini.ssl_verify' => '']);
        $this->assertTrue(TlsVerification::for('gemini'));
    }

    public function test_un_valore_vero_lascia_la_verifica_attiva(): void
    {
        foreach (['true', '1', 1, true] as $valore) {
            TlsVerification::resetWarnings();
            config(['services.gemini.ssl_verify' => $valore]);
            $this->assertTrue(TlsVerification::for('gemini'));
        }
    }

    public function test_fuori_produzione_un_false_esplicito_disattiva_la_verifica_con_warning(): void
    {
        app()['env'] = 'local';
        config(['services.gemini.ssl_verify' => 'false']);

        Log::shouldReceive('warning')->once()->withArgs(
            fn (string $message): bool => str_contains($message, '[TLS]')
                && str_contains($message, 'gemini')
        );

        $this->assertFalse(TlsVerification::for('gemini'));
    }

    public function test_in_produzione_un_false_viene_ignorato(): void
    {
        app()['env'] = 'production';
        config(['services.gemini.ssl_verify' => 'false']);

        Log::shouldReceive('warning')->once()->withArgs(
            fn (string $message): bool => str_contains($message, 'produzione')
        );

        $this->assertTrue(
            TlsVerification::for('gemini'),
            'In produzione la verifica TLS non deve mai essere disattivabile.'
        );
    }

    public function test_in_produzione_vale_anche_per_google_workspace(): void
    {
        app()['env'] = 'production';
        config(['services.google_workspace.ssl_verify' => '0']);

        Log::shouldReceive('warning')->once();

        $this->assertTrue(TlsVerification::for('google_workspace'));
    }

    public function test_il_ca_bundle_ha_la_precedenza_e_tiene_attiva_la_verifica(): void
    {
        $bundle = storage_path('framework/testing/cacert-test.pem');
        @mkdir(dirname($bundle), 0777, true);
        file_put_contents($bundle, '# bundle finto per il test');

        // Anche con la verifica disattivata in configurazione, il bundle
        // vince: la connessione resta verificata.
        config([
            'fianca.ca_bundle' => $bundle,
            'services.gemini.ssl_verify' => 'false',
        ]);

        $this->assertSame($bundle, TlsVerification::for('gemini'));

        @unlink($bundle);
    }

    public function test_un_ca_bundle_inesistente_viene_segnalato_e_ignorato(): void
    {
        config([
            'fianca.ca_bundle' => 'percorso/che/non/esiste/cacert.pem',
            'services.gemini.ssl_verify' => null,
        ]);

        Log::shouldReceive('warning')->once()->withArgs(
            fn (string $message): bool => str_contains($message, 'FIANCA_CA_BUNDLE')
        );

        $this->assertTrue(TlsVerification::for('gemini'));
    }

    public function test_il_warning_non_si_ripete_per_lo_stesso_servizio(): void
    {
        app()['env'] = 'local';
        config(['services.gemini.ssl_verify' => 'false']);

        Log::shouldReceive('warning')->once();

        TlsVerification::for('gemini');
        TlsVerification::for('gemini');
        TlsVerification::for('gemini');
    }

    public function test_nessun_servizio_legge_piu_la_configurazione_per_conto_proprio(): void
    {
        // Se qualcuno reintroducesse la vecchia logica "spegni in local",
        // questo test lo intercetta.
        $files = [
            'app/Services/Drive/GoogleDriveBrowser.php',
            'app/Services/Drive/GoogleDriveVisuraFetcher.php',
            'app/Services/Gemini/GeminiContractPlannerService.php',
            'app/Services/Gemini/GeminiSurveyReportService.php',
            'app/Services/Gemini/GeminiVisuraExtractor.php',
            'app/Services/InterventionGeneratorService.php',
            'app/Http/Controllers/GoogleWorkspaceController.php',
        ];

        foreach ($files as $file) {
            $source = file_get_contents(base_path($file));

            $this->assertStringNotContainsString(
                "environment('local')",
                $source,
                "{$file} non deve decidere la verifica TLS in base all'ambiente."
            );

            $this->assertStringNotContainsString(
                'ssl_verify',
                $source,
                "{$file} deve passare da TlsVerification, non leggere la configurazione."
            );
        }
    }
}
