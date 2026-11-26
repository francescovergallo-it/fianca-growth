<?php

namespace Tests\Feature\Monitoring;

use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * La verifica del ripristino.
 *
 * Il database contiene i **percorsi** dei documenti, non i documenti. Un
 * ripristino del solo database — o con un archivio dello storage più vecchio
 * del dump — dà una piattaforma che parte, mostra le pratiche, elenca i
 * documenti e risponde «file non trovato» a ogni download. È lo scenario
 * peggiore proprio perché **sembra funzionare**.
 *
 * Il test che conta davvero è l'ultimo: su un archivio **vuoto** il comando
 * non deve dire «ok». Se lo dicesse, la prova di ripristino risulterebbe
 * superata senza aver verificato niente — ed è esattamente come una prova di
 * backup finisce per mentire.
 */
class VerifyRestoreTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private DocumentType $tipo;

    private string $radice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        User::factory()->admin()->create();

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

        $this->tipo = DocumentType::query()->create([
            'code' => 'visura_camerale',
            'name' => 'Visura camerale',
            'is_base_document' => true,
            'requires_year' => false,
        ]);

        // Una radice finta per lo storage «ripristinato»: la verifica guarda
        // il filesystem, quindi serve un filesystem vero.
        $this->radice = sys_get_temp_dir().'/fianca-restore-'.uniqid();
        mkdir($this->radice.'/clients/1', 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->radice)) {
            foreach (array_reverse(
                iterator_to_array(
                    new \RecursiveIteratorIterator(
                        new \RecursiveDirectoryIterator($this->radice, \FilesystemIterator::SKIP_DOTS),
                        \RecursiveIteratorIterator::CHILD_FIRST
                    )
                )
            ) as $voce) {
                $voce->isDir() ? @rmdir($voce->getPathname()) : @unlink($voce->getPathname());
            }

            @rmdir($this->radice);
        }

        parent::tearDown();
    }

    private function documento(string $percorso, ?string $contenuto = 'contenuto'): ClientDocument
    {
        if ($contenuto !== null) {
            $file = $this->radice.'/'.$percorso;

            if (! is_dir(dirname($file))) {
                mkdir(dirname($file), 0777, true);
            }

            file_put_contents($file, $contenuto);
        }

        return ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'document_type_id' => $this->tipo->id,
            'title' => 'Documento '.$percorso,
            'disk' => 'local',
            'path' => $percorso,
            'original_filename' => basename($percorso),
            'mime_type' => 'application/pdf',
            'size_bytes' => strlen((string) $contenuto),
            'file_hash' => $contenuto === null ? null : hash('sha256', $contenuto),
            'source' => ClientDocument::SOURCE_STAFF,
            'verification_status' => ClientDocument::VERIFICATION_PENDING,
            'is_current' => true,
            'version' => 1,
        ]);
    }

    public function test_quando_i_file_ci_sono_la_verifica_passa(): void
    {
        $this->documento('clients/1/visura.pdf');
        $this->documento('clients/1/durc.pdf');

        $this->artisan('fianca:verify-restore', ['--root' => $this->radice])
            ->expectsOutputToContain('2 documenti controllati')
            ->expectsOutputToContain('tutti i file dei documenti sono presenti')
            ->assertSuccessful();
    }

    public function test_un_file_mancante_fa_fallire_la_verifica(): void
    {
        $this->documento('clients/1/visura.pdf');

        // La riga c'è, il file no: è il ripristino che sembra riuscito.
        $this->documento('clients/1/perduto.pdf', null);

        $this->artisan('fianca:verify-restore', ['--root' => $this->radice])
            ->expectsOutputToContain('perduto.pdf')
            ->expectsOutputToContain('NON e\' completo')
            ->assertFailed();
    }

    public function test_un_file_troncato_si_vede_solo_con_gli_hash(): void
    {
        $documento = $this->documento('clients/1/visura.pdf');

        // Il file c'è ma è stato troncato: la presenza non basta a dirlo.
        file_put_contents($this->radice.'/clients/1/visura.pdf', 'tron');

        $this->artisan('fianca:verify-restore', ['--root' => $this->radice])
            ->assertSuccessful();

        $this->artisan('fianca:verify-restore', [
            '--root' => $this->radice,
            '--check-hash' => true,
        ])
            ->expectsOutputToContain('diverso: #'.$documento->id)
            ->assertFailed();
    }

    public function test_la_verifica_attraversa_tutti_gli_studi(): void
    {
        $altro = Client::query()->create([
            'tenant_id' => 'altro-studio',
            'company_name' => 'Beta S.r.l.',
            'company_size' => 'micro',
        ]);

        ClientDocument::query()->create([
            'tenant_id' => 'altro-studio',
            'client_id' => $altro->id,
            'document_type_id' => $this->tipo->id,
            'title' => 'Visura di un altro studio',
            'disk' => 'local',
            'path' => 'clients/2/visura.pdf',
            'original_filename' => 'visura.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 10,
            'source' => ClientDocument::SOURCE_STAFF,
            'verification_status' => ClientDocument::VERIFICATION_PENDING,
            'is_current' => true,
            'version' => 1,
        ]);

        /*
         * Un ripristino che perde i documenti di un solo studio è il guasto
         * che un controllo filtrato per studio non vedrebbe - e sarebbe quello
         * studio a scoprirlo, per conto suo.
         */
        $this->artisan('fianca:verify-restore', ['--root' => $this->radice])
            ->expectsOutputToContain('1 documenti controllati')
            ->assertFailed();
    }

    public function test_una_riga_senza_percorso_non_e_un_file_mancante(): void
    {
        ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'document_type_id' => $this->tipo->id,
            'title' => 'Riga senza file',
            'disk' => 'local',
            'path' => '',
            'original_filename' => 'niente.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 0,
            'source' => ClientDocument::SOURCE_STAFF,
            'verification_status' => ClientDocument::VERIFICATION_PENDING,
            'is_current' => true,
            'version' => 1,
        ]);

        // Contata a parte: se finisse fra i mancanti, farebbe sembrare rotto
        // un ripristino che è andato bene.
        $this->artisan('fianca:verify-restore', ['--root' => $this->radice])
            ->expectsOutputToContain('righe senza percorso')
            ->assertSuccessful();
    }

    public function test_senza_radice_il_comando_si_rifiuta(): void
    {
        $this->artisan('fianca:verify-restore')
            ->expectsOutputToContain('Serve la radice')
            ->assertFailed();
    }

    public function test_una_radice_che_non_esiste_si_dichiara(): void
    {
        $this->artisan('fianca:verify-restore', ['--root' => $this->radice.'/inesistente'])
            ->expectsOutputToContain('non esiste')
            ->assertFailed();
    }

    public function test_zero_documenti_non_e_un_successo(): void
    {
        /*
         * Il test che conta.
         *
         * Su un database senza documenti il comando passerebbe sempre, e la
         * prova di ripristino risulterebbe superata senza aver verificato
         * niente: è esattamente così che una prova di backup finisce per
         * mentire. Esce con successo - non c'è niente che sia andato storto -
         * ma lo dice.
         */
        $this->artisan('fianca:verify-restore', ['--root' => $this->radice])
            // Una sottostringa per riga: due sulla stessa riga si escludono a
            // vicenda, perche' la prima consuma la riga che le contiene
            // entrambe.
            ->expectsOutputToContain('NESSUN documento in archivio')
            ->expectsOutputToContain('qui no')
            ->assertSuccessful();
    }
}
