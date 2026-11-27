<?php

namespace Tests\Feature\Security;

use App\Services\Drive\DriveFolderProvisioner;
use App\Services\Integrations\Notion\NotionSyncService;
use Tests\TestCase;

/**
 * Nei test nessuna integrazione esterna è attiva.
 *
 * Il 27/11/2026 si è visto che i test ereditavano la configurazione del .env
 * locale: con credenziali vere, ogni test che faceva avanzare una pratica
 * (coda sincrona) chiamava davvero Google Drive per creare le cartelle — nel
 * Drive condiviso dello studio, con i nomi delle aziende finte dei test.
 *
 * phpunit.xml ora le spegne. Questo test fallisce se una torna attiva: un test
 * che ha bisogno di un'integrazione la finge con config() e un mock, non con
 * la rete.
 */
class ExternalIntegrationsOffTest extends TestCase
{
    public function test_il_drive_non_e_raggiungibile_dai_test(): void
    {
        $this->assertEmpty(config('services.google_drive.shared_drive_id'));
        $this->assertEmpty(config('services.google_drive.service_account_credentials'));
        $this->assertEmpty(config('services.google_drive.impersonated_user'));
        $this->assertFalse(app(DriveFolderProvisioner::class)->isReady());
    }

    public function test_calendario_vertex_e_workspace_sono_spenti(): void
    {
        $this->assertEmpty(config('services.google_calendar.credentials'));
        $this->assertEmpty(config('services.vertex_ai.credentials'));
        $this->assertEmpty(config('services.google_workspace.client_secret'));
    }

    public function test_notion_e_spento(): void
    {
        $this->assertFalse((bool) config('notion.enabled'));
        $this->assertFalse(app(NotionSyncService::class)->isEnabled());
    }

    public function test_le_chiavi_dei_modelli_e_telegram_sono_vuote(): void
    {
        $this->assertEmpty(config('services.claude.api_key'));
        $this->assertEmpty(config('services.gemini.api_key'));
        $this->assertEmpty(config('telegram.bot_token'));
    }
}
