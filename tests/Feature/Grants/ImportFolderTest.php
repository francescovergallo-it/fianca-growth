<?php

namespace Tests\Feature\Grants;

use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\ProcurementDocument;
use App\Models\User;
use Database\Seeders\DocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * L'import dei documenti di una pratica da una cartella.
 *
 * Le pratiche già gestite hanno i documenti su un NAS o su un Drive condiviso:
 * caricarli uno per uno dall'interfaccia, per decine di pratiche, significa non
 * caricarli.
 *
 * Le due cose che l'import **non** fa, e sono il punto:
 *
 * - **non indovina il tipo dal contenuto.** Riconosce dal nome del file, per
 *   parole chiave — ripetibile e spiegabile — e quello che non riconosce entra
 *   come «Altro documento», **visibile**. Un documento con il tipo sbagliato è
 *   peggio di uno senza tipo, perché il secondo si vede;
 * - **non abbina a un acquisto.** L'abbinamento passa dalla coda dove lo
 *   conferma una persona: un import che abbina da sé riempirebbe i dossier di
 *   documenti plausibili e sbagliati.
 */
class ImportFolderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private GrantApplication $pratica;

    private string $cartella;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');

        $this->seed(DocumentTypeSeeder::class);

        $this->admin = User::factory()->admin()->create();

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

        $programma = GrantProgram::query()->create([
            'tenant_id' => 'default',
            'name' => 'MiniPIA',
            'authority' => 'Regione Puglia',
            'is_active' => true,
        ]);

        $this->pratica = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'grant_program_id' => $programma->id,
            'title' => 'Pratica di prova',
            'code' => 'PR-1',
            'created_by' => $this->admin->id,
        ]);

        $this->cartella = sys_get_temp_dir().'/import-'.uniqid();
        mkdir($this->cartella.'/fatture', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cartella.'/*/*') ?: [] as $file) {
            @unlink($file);
        }

        foreach (glob($this->cartella.'/*') ?: [] as $voce) {
            is_dir($voce) ? @rmdir($voce) : @unlink($voce);
        }

        @rmdir($this->cartella);

        parent::tearDown();
    }

    private function file(string $nome, string $sottocartella = ''): void
    {
        $percorso = $this->cartella
            .($sottocartella === '' ? '' : '/'.$sottocartella)
            .'/'.$nome;

        file_put_contents($percorso, "%PDF-1.4\ncontenuto di prova\n%%EOF\n");
    }

    // ------------------------------------------------------------------
    // Il riconoscimento dal nome
    // ------------------------------------------------------------------

    public function test_i_tipi_si_riconoscono_dal_nome_del_file(): void
    {
        $this->file('Visura camerale 2026.pdf');
        $this->file('DURC settembre.pdf');
        $this->file('DDT 1234.pdf');
        $this->file('Contabile bonifico.pdf');

        $this->artisan('fianca:import-folder', [
            'application' => $this->pratica->id,
            'path' => $this->cartella,
            '--actor' => $this->admin->id,
        ])
            ->expectsOutputToContain('Importati: 4 file')
            ->assertSuccessful();

        $tipi = ClientDocument::query()
            ->with('documentType')
            ->get()
            ->map(fn (ClientDocument $d): string => (string) $d->documentType?->code)
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            ['contabile_bonifico', 'ddt', 'durc', 'visura_camerale'],
            $tipi
        );
    }

    public function test_quello_che_non_si_riconosce_entra_come_altro_e_si_dichiara(): void
    {
        $this->file('scansione_0012.pdf');

        $this->artisan('fianca:import-folder', [
            'application' => $this->pratica->id,
            'path' => $this->cartella,
            '--actor' => $this->admin->id,
        ])
            /*
             * Si dichiara: un documento con il tipo sbagliato è peggio di uno
             * senza tipo, perché il secondo si vede.
             */
            ->expectsOutputToContain('non riconosciuti dal nome')
            ->assertSuccessful();

        $documento = ClientDocument::query()->with('documentType')->first();

        $this->assertSame('altro', $documento->documentType?->code);
    }

    public function test_il_riconoscimento_e_su_parola_intera(): void
    {
        // «ordine» dentro «straordinario» non è una conferma d'ordine.
        $this->file('Manutenzione straordinaria capannone.pdf');

        $this->artisan('fianca:import-folder', [
            'application' => $this->pratica->id,
            'path' => $this->cartella,
            '--actor' => $this->admin->id,
        ])->assertSuccessful();

        $this->assertSame(
            'altro',
            ClientDocument::query()->with('documentType')->first()->documentType?->code
        );
    }

    public function test_l_import_legge_anche_le_sottocartelle(): void
    {
        $this->file('Visura.pdf');
        $this->file('Fattura 12.pdf', 'fatture');

        $this->artisan('fianca:import-folder', [
            'application' => $this->pratica->id,
            'path' => $this->cartella,
            '--actor' => $this->admin->id,
        ])
            ->expectsOutputToContain('Importati: 2 file')
            ->assertSuccessful();
    }

    // ------------------------------------------------------------------
    // Cosa si salta
    // ------------------------------------------------------------------

    public function test_le_estensioni_estranee_si_saltano(): void
    {
        $this->file('Visura.pdf');

        file_put_contents($this->cartella.'/Thumbs.db', 'spazzatura');
        file_put_contents($this->cartella.'/appunti.txt', 'note');

        $this->artisan('fianca:import-folder', [
            'application' => $this->pratica->id,
            'path' => $this->cartella,
            '--actor' => $this->admin->id,
        ])
            ->expectsOutputToContain('Importati: 1 file')
            ->assertSuccessful();

        /*
         * Una cartella copiata da un NAS contiene file di sistema e
         * miniature: importarli riempirebbe l'archivio di spazzatura con
         * l'aria di documenti.
         */
        $this->assertSame(1, ClientDocument::query()->count());
    }

    public function test_i_lock_di_office_si_saltano(): void
    {
        $this->file('Contratto.docx');
        file_put_contents($this->cartella.'/~$Contratto.docx', 'lock');

        $this->artisan('fianca:import-folder', [
            'application' => $this->pratica->id,
            'path' => $this->cartella,
            '--actor' => $this->admin->id,
        ])
            ->expectsOutputToContain('Importati: 1 file')
            ->assertSuccessful();
    }

    public function test_una_cartella_senza_file_importabili_lo_dice(): void
    {
        file_put_contents($this->cartella.'/note.txt', 'niente');

        $this->artisan('fianca:import-folder', [
            'application' => $this->pratica->id,
            'path' => $this->cartella,
            '--actor' => $this->admin->id,
        ])
            ->expectsOutputToContain('Nessun file importabile')
            ->expectsOutputToContain('Estensioni accettate')
            ->assertSuccessful();
    }

    // ------------------------------------------------------------------
    // Le condizioni
    // ------------------------------------------------------------------

    public function test_senza_autore_l_import_non_parte(): void
    {
        $this->file('Visura.pdf');

        /*
         * Fra sei mesi, su un documento importato, la prima domanda è «chi
         * l'ha messo qui»: una traccia senza nome non risponde, e un nome
         * inventato risponde male.
         */
        $this->artisan('fianca:import-folder', [
            'application' => $this->pratica->id,
            'path' => $this->cartella,
        ])
            ->expectsOutputToContain('Serve un utente')
            ->assertFailed();

        $this->assertSame(0, ClientDocument::query()->count());
    }

    public function test_la_prova_a_vuoto_non_scrive_e_non_chiede_l_autore(): void
    {
        $this->file('Visura camerale.pdf');
        $this->file('DDT 99.pdf');

        $this->artisan('fianca:import-folder', [
            'application' => $this->pratica->id,
            'path' => $this->cartella,
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('PROVA A VUOTO')
            ->expectsOutputToContain('Sarebbero importati: 2 file')
            ->assertSuccessful();

        /*
         * Su una cartella di centinaia di file, scoprire che il
         * riconoscimento sbaglia DOPO averli importati significa ripulire
         * l'archivio.
         */
        $this->assertSame(0, ClientDocument::query()->count());
    }

    public function test_una_cartella_che_non_esiste_lo_dice(): void
    {
        $this->artisan('fianca:import-folder', [
            'application' => $this->pratica->id,
            'path' => $this->cartella.'/inesistente',
            '--actor' => $this->admin->id,
        ])
            ->expectsOutputToContain('non esiste')
            ->assertFailed();
    }

    public function test_una_pratica_che_non_esiste_lo_dice(): void
    {
        $this->artisan('fianca:import-folder', [
            'application' => 99999,
            'path' => $this->cartella,
            '--actor' => $this->admin->id,
        ])
            ->expectsOutputToContain('Pratica non trovata')
            ->assertFailed();
    }

    // ------------------------------------------------------------------
    // Quello che l'import non fa
    // ------------------------------------------------------------------

    public function test_nessun_documento_viene_abbinato_a_un_acquisto(): void
    {
        $this->file('Fattura 12.pdf');

        $this->artisan('fianca:import-folder', [
            'application' => $this->pratica->id,
            'path' => $this->cartella,
            '--actor' => $this->admin->id,
        ])
            /*
             * Un import che abbina da sé riempirebbe i dossier di documenti
             * plausibili e sbagliati.
             */
            ->expectsOutputToContain('Nessun documento è stato abbinato')
            ->assertSuccessful();

        $this->assertSame(0, ProcurementDocument::query()->count());
    }

    public function test_non_si_inventa_la_data_del_documento(): void
    {
        $this->file('Visura camerale.pdf');

        $this->artisan('fianca:import-folder', [
            'application' => $this->pratica->id,
            'path' => $this->cartella,
            '--actor' => $this->admin->id,
        ])->assertSuccessful();

        /*
         * La data del documento sta sul documento, non nel nome del file:
         * dedurla dalla data di modifica produrrebbe scadenze calcolate su
         * quando qualcuno ha copiato il file.
         */
        $this->assertNull(ClientDocument::query()->first()->document_date);
    }

    public function test_un_file_rifiutato_non_ferma_l_import(): void
    {
        // Un estratto conto con il livello di testo: il controllo della
        // redazione lo rifiuta (fase 5).
        $percorso = $this->cartella.'/Estratto conto novembre.pdf';
        file_put_contents($percorso, "%PDF-1.4\n<< /Font << /F1 1 0 R >> >>\n%%EOF\n");

        $this->file('Visura camerale.pdf');

        $this->artisan('fianca:import-folder', [
            'application' => $this->pratica->id,
            'path' => $this->cartella,
            '--actor' => $this->admin->id,
        ])
            ->expectsOutputToContain('1 saltati')
            ->expectsOutputToContain('1 file con problemi')
            ->assertSuccessful();

        /*
         * Su centinaia di file, fermarsi al primo problema significherebbe
         * ricominciare ogni volta: si conta, si dice quale, e si va avanti.
         */
        $this->assertSame(1, ClientDocument::query()->count());
    }

    public function test_l_origine_resta_scritta_sul_documento(): void
    {
        $this->file('Visura camerale.pdf');

        $this->artisan('fianca:import-folder', [
            'application' => $this->pratica->id,
            'path' => $this->cartella,
            '--actor' => $this->admin->id,
        ])->assertSuccessful();

        // Fra un anno, «da dove viene questo documento» ha una risposta.
        $this->assertStringContainsString(
            'Importato da cartella',
            (string) ClientDocument::query()->first()->notes
        );
    }
}
