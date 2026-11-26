<?php

namespace Tests\Feature\Grants;

use App\Enums\AlertType;
use App\Enums\GrantApplicationStatus;
use App\Enums\RuleSeverity;
use App\Models\Alert;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientPerson;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Documents\ClientDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Due controlli che nessuna verifica di scadenza poteva fare.
 *
 * Hanno in comune il difetto: il documento, **alla data della verifica, è in
 * regola**. Il problema sta altrove, e per questo passava in silenzio.
 *
 * - il **titolo di disponibilità della sede** è valido alla domanda e
 *   insufficiente per la misura, perché scade prima della fine del vincolo.
 *   Il buco si scopre al controllo dopo l'erogazione, quando cambiare
 *   contratto non sana più il passato;
 * - la **carta d'identità cartacea** può essere valida per anni, ma dal
 *   31/01/2027 quel *formato* non vale verso la pubblica amministrazione (DL
 *   108/2026 art. 11). Una domanda presentata dopo è una domanda da rifare.
 */
class RetentionAndPaperIdAlertTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');

        Carbon::setTestNow('2026-11-26');

        $this->admin = User::factory()->admin()->create();

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Il vincolo del bando e la sede
    // ------------------------------------------------------------------

    private function pratica(?int $mesiVincolo, ?string $fineInvestimento): GrantApplication
    {
        $programma = GrantProgram::query()->create([
            'tenant_id' => 'default',
            'name' => 'Bando di prova',
            'authority' => 'Regione',
            'retention_months' => $mesiVincolo,
            'is_active' => true,
        ]);

        return GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'grant_program_id' => $programma->id,
            'title' => 'Pratica di prova',
            'code' => 'PR-1',
            'status' => GrantApplicationStatus::InPreparazione->value,
            'investment_end_date' => $fineInvestimento,
            'created_by' => $this->admin->id,
        ]);
    }

    private function titoloSede(?string $scadenza): ClientDocument
    {
        $tipo = DocumentType::query()->firstOrCreate(
            ['code' => 'titolo_disponibilita_sede'],
            [
                'name' => 'Titolo di disponibilità della sede',
                'expiry_source' => DocumentType::EXPIRY_ON_DOCUMENT,
                'is_base_document' => true,
                'requires_year' => false,
            ]
        );

        return app(ClientDocumentService::class)->store(
            client: $this->client,
            type: $tipo,
            file: UploadedFile::fake()->create('contratto.pdf', 10, 'application/pdf'),
            data: [
                'title' => 'Contratto di locazione',
                'document_date' => '2024-01-01',
                'expires_at' => $scadenza,
                'has_no_expiry' => $scadenza === null,
            ],
            actor: $this->admin,
        );
    }

    private function avvisa(GrantApplication $pratica): void
    {
        app(AlertEngine::class)->applicationAlerts($pratica);
    }

    private function avviso(AlertType $tipo): ?Alert
    {
        return Alert::query()->where('type', $tipo->value)->first();
    }

    public function test_la_sede_che_scade_prima_del_vincolo_viene_segnalata(): void
    {
        // Investimento che finisce il 30/06/2027, vincolo di 36 mesi: la sede
        // deve restare disponibile fino al 30/06/2030.
        $pratica = $this->pratica(36, '2027-06-30');
        $this->titoloSede('2028-12-31');

        $this->avvisa($pratica);

        $avviso = $this->avviso(AlertType::SiteTitleShorterThanRetention);

        /*
         * Il titolo è valido oggi, valido alla domanda, e insufficiente per la
         * misura: è precisamente il caso che nessun controllo di scadenza
         * vedeva.
         */
        $this->assertNotNull($avviso);
        $this->assertStringContainsString('31/12/2028', $avviso->staff_message);
        $this->assertStringContainsString('30/06/2030', $avviso->staff_message);
        $this->assertStringContainsString('proroga', $avviso->staff_message);
        $this->assertSame('2030-06-30', $avviso->context['retention_ends_at']);
    }

    public function test_l_avviso_e_un_avviso_e_non_un_blocco(): void
    {
        $pratica = $this->pratica(36, '2027-06-30');
        $this->titoloSede('2028-12-31');

        $this->avvisa($pratica);

        /*
         * Il titolo c'è e la domanda si presenta: manca la copertura FUTURA, e
         * si risolve con una proroga. Bloccare la pratica fermerebbe un lavoro
         * che si può fare; tacere lascerebbe scoprire il buco al controllo.
         */
        $this->assertSame(
            RuleSeverity::Warning,
            $this->avviso(AlertType::SiteTitleShorterThanRetention)?->severity
        );
    }

    public function test_la_sede_che_copre_il_vincolo_non_genera_avvisi(): void
    {
        $pratica = $this->pratica(36, '2027-06-30');
        $this->titoloSede('2030-07-01');

        $this->avvisa($pratica);

        $this->assertNull($this->avviso(AlertType::SiteTitleShorterThanRetention));
    }

    public function test_la_sede_in_proprieta_copre_qualunque_vincolo(): void
    {
        $pratica = $this->pratica(36, '2027-06-30');

        // Dichiarata senza scadenza: proprietà o durata indeterminata.
        $this->titoloSede(null);

        $this->avvisa($pratica);

        $this->assertNull($this->avviso(AlertType::SiteTitleShorterThanRetention));
    }

    public function test_senza_la_durata_del_vincolo_il_confronto_non_si_fa(): void
    {
        $pratica = $this->pratica(null, '2027-06-30');
        $this->titoloSede('2028-12-31');

        $this->avvisa($pratica);

        /*
         * E non si fa in silenzio per caso: un avviso calcolato su una durata
         * inventata sarebbe peggio del controllo che non c'era, perché
         * sembrerebbe verificato.
         */
        $this->assertNull($this->avviso(AlertType::SiteTitleShorterThanRetention));
    }

    public function test_senza_la_fine_dell_investimento_il_confronto_non_si_fa(): void
    {
        $pratica = $this->pratica(36, null);
        $this->titoloSede('2028-12-31');

        $this->avvisa($pratica);

        $this->assertNull($this->avviso(AlertType::SiteTitleShorterThanRetention));
    }

    public function test_senza_titolo_in_archivio_se_ne_occupa_un_altro_avviso(): void
    {
        $pratica = $this->pratica(36, '2027-06-30');

        $this->avvisa($pratica);

        // Il titolo mancante lo segnala l'avviso sui documenti obbligatori:
        // due avvisi sulla stessa cosa si imparano a ignorare entrambi.
        $this->assertNull($this->avviso(AlertType::SiteTitleShorterThanRetention));
    }

    // ------------------------------------------------------------------
    // Le carte d'identità cartacee
    // ------------------------------------------------------------------

    private function persona(string $tipoDocumento): ClientPerson
    {
        return ClientPerson::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'full_name' => 'Mario Rossi',
            'is_legal_representative' => true,
            'identity_document_type' => $tipoDocumento,
            'identity_document_expires_at' => '2031-05-10',
            'source' => ClientPerson::SOURCE_MANUAL,
        ]);
    }

    public function test_la_carta_cartacea_viene_segnalata_prima_della_scadenza(): void
    {
        $this->persona(ClientPerson::DOCUMENT_TYPE_PAPER_ID);

        app(AlertEngine::class)->forClient($this->client);

        $avviso = $this->avviso(AlertType::PaperIdentityCardDeadline);

        /*
         * Il documento scade nel 2031 e nessun controllo di scadenza aveva
         * niente da dire. Ma dal 31/01/2027 quel formato non vale verso la PA:
         * al 26/11/2026 mancano 66 giorni, dentro il preavviso di 90.
         */
        $this->assertNotNull($avviso);
        $this->assertStringContainsString('31/01/2027', $avviso->staff_message);
        $this->assertStringContainsString('Mario Rossi', $avviso->staff_message);
        $this->assertStringContainsString('CIE', $avviso->staff_message);
    }

    public function test_al_cliente_si_scrive_perche_la_cie_la_richiede_lui(): void
    {
        $this->persona(ClientPerson::DOCUMENT_TYPE_PAPER_ID);

        app(AlertEngine::class)->forClient($this->client);

        // In Comune ci va lui: un avviso solo interno non fa partire la
        // pratica che serve.
        $this->assertNotNull($this->avviso(AlertType::PaperIdentityCardDeadline)?->client_message);
    }

    public function test_la_cie_non_genera_avvisi(): void
    {
        $this->persona('carta_identita');

        app(AlertEngine::class)->forClient($this->client);

        $this->assertNull($this->avviso(AlertType::PaperIdentityCardDeadline));
    }

    public function test_dopo_la_data_il_messaggio_cambia(): void
    {
        Carbon::setTestNow('2027-03-01');

        $this->persona(ClientPerson::DOCUMENT_TYPE_PAPER_ID);

        app(AlertEngine::class)->forClient($this->client);

        $avviso = $this->avviso(AlertType::PaperIdentityCardDeadline);

        $this->assertNotNull($avviso);
        $this->assertStringContainsString('non è più utilizzabile', $avviso->staff_message);
    }

    public function test_fuori_dal_preavviso_non_si_dice_niente(): void
    {
        // Un anno prima: la finestra è lontana, e un avviso dato troppo presto
        // si impara a scorrere.
        Carbon::setTestNow('2026-01-01');

        $this->persona(ClientPerson::DOCUMENT_TYPE_PAPER_ID);

        app(AlertEngine::class)->forClient($this->client);

        $this->assertNull($this->avviso(AlertType::PaperIdentityCardDeadline));
    }

    public function test_svuotando_la_data_in_configurazione_l_avviso_tace(): void
    {
        /*
         * Serve per le proroghe, che su queste finestre sono frequenti: un
         * avviso che continua a comparire dopo una proroga insegna a ignorare
         * gli avvisi.
         */
        config(['finanza.documents.paper_identity_card_deadline' => '']);

        $this->persona(ClientPerson::DOCUMENT_TYPE_PAPER_ID);

        app(AlertEngine::class)->forClient($this->client);

        $this->assertNull($this->avviso(AlertType::PaperIdentityCardDeadline));
    }

    public function test_la_data_viene_dalla_configurazione_e_non_dal_codice(): void
    {
        config(['finanza.documents.paper_identity_card_deadline' => '2028-06-30']);

        $this->persona(ClientPerson::DOCUMENT_TYPE_PAPER_ID);

        app(AlertEngine::class)->forClient($this->client);

        // Al 26/11/2026 il 30/06/2028 è fuori dal preavviso: la data spostata
        // sposta l'avviso, che è il motivo per cui sta in configurazione.
        $this->assertNull($this->avviso(AlertType::PaperIdentityCardDeadline));
    }
}
