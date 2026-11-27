<?php

namespace Tests\Feature\Documents;

use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\Delegation;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\Documents\SignatureInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Deleghe e firme digitali — il modulo che resta BLOCCATO.
 *
 * Nella riunione è emersa l'ipotesi di caricare in piattaforma firma e timbro
 * del cliente. La consulente ha segnalato i rischi, ed è stato deciso di
 * **sentire un legale**.
 *
 * Quindi qui c'è solo quello che il brief autorizza: il **registro** delle
 * deleghe (che esiste già su carta), l'interruttore **spento**, e il
 * riconoscimento dei documenti firmati digitalmente.
 *
 * I due test che contano più degli altri:
 *
 * - **non esiste nessuna tabella per firme o timbri**: se esistesse, qualcuno
 *   ci caricherebbe un'immagine aspettandosi che serva a qualcosa, e il parere
 *   legale arriverebbe su una funzione già in uso;
 * - l'ispezione di una firma digitale dice **«firmato da X»** e non «firma
 *   valida»: la seconda è un'affermazione legale, e produrla da un'ispezione
 *   del file significherebbe dichiarare valido anche un certificato revocato.
 */
class DelegationAndSignatureTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    private string $cartella;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        Carbon::setTestNow('2026-11-26');

        $this->admin = User::factory()->admin()->create();

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Alfa S.r.l.',
            'company_size' => 'micro',
        ]);

        $this->cartella = sys_get_temp_dir().'/firme-'.uniqid();
        mkdir($this->cartella, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cartella.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->cartella);

        Carbon::setTestNow();

        parent::tearDown();
    }

    private function documento(): ClientDocument
    {
        $tipo = DocumentType::query()->firstOrCreate(
            ['code' => 'mandato_delega'],
            ['name' => 'Mandato di delega', 'is_base_document' => true]
        );

        return ClientDocument::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->client->id,
            'document_type_id' => $tipo->id,
            'title' => 'Delega firmata',
            'disk' => 'local',
            'path' => 'clients/1/delega.pdf',
            'original_filename' => 'delega.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 100,
            'source' => ClientDocument::SOURCE_STAFF,
            'verification_status' => ClientDocument::VERIFICATION_PENDING,
            'is_current' => true,
            'version' => 1,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function delega(array $extra = []): Delegation
    {
        return Delegation::query()->create(array_merge([
            'client_id' => $this->client->id,
            'grantor_name' => 'Mario Rossi',
            'grantor_role' => 'Amministratore unico',
            'agent_name' => 'Serena',
            'scope' => 'Presentazione della domanda sul portale regionale',
            'limits' => 'Solo per la presentazione, previa autorizzazione scritta per ogni invio',
            'valid_from' => '2026-01-01',
            'valid_to' => '2027-12-31',
            'signed_document_id' => $this->documento()->id,
            'created_by' => $this->admin->id,
        ], $extra));
    }

    // ------------------------------------------------------------------
    // I confini del modulo (usi autorizzati il 27/11/2026)
    // ------------------------------------------------------------------

    public function test_l_interruttore_del_modulo_e_spento_di_default(): void
    {
        /*
         * Il parere legale ha autorizzato due usi, ma il modulo si accende
         * per installazione, non da solo: una pagina «Deleghe e firme»
         * visibile dove nessuno l'ha attivata farebbe caricare timbri a chi
         * non sa che cosa ne farà lo studio.
         */
        $this->assertFalse((bool) config('fianca.signature_module_enabled'));
    }

    public function test_nessuna_colonna_per_credenziali_di_firma(): void
    {
        /*
         * Prima della fase autorizzata, qui c'era il test che impediva
         * QUALSIASI tabella per firme o timbri. Ora le tabelle ci sono, per i
         * due usi autorizzati, e il guardiano diventa quello dei confini: la
         * firma digitale resta fuori, quindi nessuna colonna può contenere
         * PIN, OTP, password o credenziali. Se un giorno qualcuno ne
         * aggiungesse una, questo test fallirebbe prima del codice.
         */
        $vietate = ['pin', 'otp', 'password', 'credential', 'secret', 'token', 'private_key', 'certificate'];

        foreach (['signature_assets', 'signature_usages', 'delegations'] as $tabella) {
            $this->assertTrue(Schema::hasTable($tabella), "Manca la tabella «{$tabella}».");

            foreach (Schema::getColumnListing($tabella) as $colonna) {
                foreach ($vietate as $parola) {
                    $this->assertStringNotContainsString(
                        $parola,
                        mb_strtolower($colonna),
                        "«{$tabella}.{$colonna}»: la piattaforma non conserva credenziali di firma."
                    );
                }
            }
        }
    }

    public function test_l_immagine_non_sta_mai_in_tabella(): void
    {
        /*
         * La riga dell'archivio ha il percorso del file CIFRATO e l'impronta,
         * mai l'immagine: una colonna «content» o «image» la porterebbe in
         * chiaro in ogni copia del database.
         */
        $colonne = Schema::getColumnListing('signature_assets');

        foreach (['content', 'image', 'data', 'blob', 'base64'] as $parola) {
            foreach ($colonne as $colonna) {
                $this->assertStringNotContainsString($parola, mb_strtolower($colonna));
            }
        }

        $this->assertContains('plain_sha256', $colonne);
    }

    public function test_le_vecchie_tabelle_vietate_non_esistono(): void
    {
        $tabelle = collect(Schema::getTableListing(schemaQualified: false))->map(fn ($n): string => (string) $n);

        foreach (['signatures', 'stamps', 'client_signatures', 'signature_images', 'signature_credentials'] as $vietata) {
            $this->assertFalse($tabelle->contains($vietata), "La tabella «{$vietata}» non deve esistere.");
        }
    }

    public function test_il_registro_non_si_chiama_come_il_mandato_professionale(): void
    {
        /*
         * L'elenco delle tabelle dallo schema, non da `sqlite_master`.
         *
         * Fino al 27/11/2026 questi due test interrogavano `sqlite_master`, che
         * esiste solo su SQLite: su MariaDB, il database di produzione, non
         * verificavano niente. Un test che tiene fermo un blocco deve
         * valere proprio dove il blocco conta.
         */
        $tabelle = collect(Schema::getTableListing(schemaQualified: false))
            ->map(fn ($n): string => (string) $n);

        /*
         * `mandates` esiste già ed è il mandato professionale, cioè l'incarico
         * con cui lo studio viene pagato: dare lo stesso nome a due cose
         * diverse sarebbe il modo di cercare un giorno le condizioni
         * economiche in mezzo alle procure.
         */
        $this->assertTrue($tabelle->contains('mandates'));
        $this->assertTrue($tabelle->contains('delegations'));
    }

    // ------------------------------------------------------------------
    // Il registro
    // ------------------------------------------------------------------

    public function test_una_delega_documentata_e_in_vigore(): void
    {
        $delega = $this->delega();

        $this->assertTrue($delega->isInForce());
        $this->assertNull($delega->problem());
    }

    public function test_senza_documento_firmato_e_un_appunto(): void
    {
        $delega = $this->delega(['signed_document_id' => null]);

        /*
         * Agire su di essa significherebbe agire su un'autorizzazione che
         * esiste solo nel database.
         */
        $this->assertFalse($delega->isDocumented());
        $this->assertFalse($delega->isInForce());
        $this->assertStringContainsString('Manca il mandato firmato', (string) $delega->problem());
    }

    public function test_una_delega_revocata_non_e_in_vigore_e_dice_quando(): void
    {
        $delega = $this->delega([
            'revoked_at' => '2026-03-03',
            'revocation_note' => 'cambio di amministratore',
        ]);

        $this->assertTrue($delega->isRevoked());
        $this->assertFalse($delega->isInForce());

        // «Revocata il 3 marzo» si risolve con una delega nuova: un booleano
        // non basta a chi deve rimediare.
        $problema = (string) $delega->problem();
        $this->assertStringContainsString('03/03/2026', $problema);
        $this->assertStringContainsString('cambio di amministratore', $problema);
    }

    public function test_una_delega_scaduta_non_e_in_vigore(): void
    {
        $delega = $this->delega(['valid_to' => '2026-10-31']);

        $this->assertFalse($delega->isInForce());
        $this->assertStringContainsString('scaduta il 31/10/2026', (string) $delega->problem());
    }

    public function test_una_delega_non_ancora_decorsa_non_e_in_vigore(): void
    {
        $delega = $this->delega(['valid_from' => '2027-01-01']);

        $this->assertFalse($delega->isInForce());
        $this->assertStringContainsString('decorre dal 01/01/2027', (string) $delega->problem());
    }

    public function test_due_condizioni_su_tre_non_bastano(): void
    {
        // Documentata e nelle date, ma revocata.
        $delega = $this->delega(['revoked_at' => '2026-06-01']);

        /*
         * Accontentarsi di due su tre è il modo di usare una delega scaduta
         * perché «il documento c'è».
         */
        $this->assertTrue($delega->isDocumented());
        $this->assertFalse($delega->isInForce());
    }

    public function test_una_delega_in_scadenza_si_riconosce(): void
    {
        $delega = $this->delega(['valid_to' => '2026-12-10']);

        // Una delega che scade è un lavoro che si ferma, e accorgersene il
        // giorno dopo costa una firma da riprendere.
        $this->assertTrue($delega->expiringWithin(30));
        $this->assertFalse($delega->expiringWithin(5));
    }

    public function test_una_delega_senza_scadenza_non_e_in_scadenza(): void
    {
        $delega = $this->delega(['valid_to' => null]);

        $this->assertFalse($delega->expiringWithin(30));
        $this->assertTrue($delega->isInForce());
    }

    public function test_i_limiti_restano_testo_e_non_caselle(): void
    {
        $delega = $this->delega();

        /*
         * Un mandato è un documento scritto, e ridurlo a caselle selezionate
         * farebbe perdere le condizioni — «previa autorizzazione scritta per
         * ogni invio» — che sono la parte che conta.
         */
        $this->assertStringContainsString('previa autorizzazione scritta', (string) $delega->limits);
    }

    // ------------------------------------------------------------------
    // Le firme digitali
    // ------------------------------------------------------------------

    public function test_un_pdf_non_firmato_si_riconosce(): void
    {
        $percorso = $this->cartella.'/semplice.pdf';
        file_put_contents($percorso, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");

        $esito = app(SignatureInspector::class)->inspect($percorso);

        $this->assertFalse($esito['signed']);
        $this->assertTrue($esito['checked']);

        // «Non firmato» non è un difetto: la maggior parte dei documenti non
        // deve essere firmata, e dirlo come un problema produrrebbe un avviso
        // su ogni fattura.
        $this->assertFalse($esito['is_problem']);
    }

    public function test_un_pdf_firmato_in_pades_si_riconosce(): void
    {
        $percorso = $this->cartella.'/firmato.pdf';

        file_put_contents($percorso, "%PDF-1.6\n"
            ."1 0 obj\n<< /Type /Sig /Filter /Adobe.PPKLite /SubFilter /ETSI.CAdES.detached "
            ."/ByteRange [0 100 200 300] >>\nendobj\n%%EOF\n");

        $esito = app(SignatureInspector::class)->inspect($percorso);

        $this->assertTrue($esito['signed']);
        $this->assertSame('PAdES', $esito['format']);
    }

    public function test_l_ispezione_non_dichiara_la_firma_valida(): void
    {
        $percorso = $this->cartella.'/firmato.pdf';

        file_put_contents($percorso, "%PDF-1.6\n"
            ."1 0 obj\n<< /Type /Sig /ByteRange [0 100 200 300] >>\nendobj\n%%EOF\n");

        $esito = app(SignatureInspector::class)->inspect($percorso);

        /*
         * «Firma valida» è un'affermazione legale: produrla da un'ispezione
         * del file significherebbe dichiarare valido anche un certificato
         * revocato o scaduto.
         */
        $this->assertStringContainsString('VALIDITÀ della firma', $esito['message']);
        $this->assertStringContainsString('non', mb_strtolower($esito['message']));
    }

    public function test_un_file_illeggibile_non_si_dichiara_non_firmato(): void
    {
        $esito = app(SignatureInspector::class)->inspect($this->cartella.'/non-esiste.pdf');

        /*
         * `null` e non `false`: chi chiama deve poter distinguere «non
         * firmato» da «non si è potuto guardare», perché nel secondo caso
         * qualcuno deve aprirlo.
         */
        $this->assertNull($esito['signed']);
        $this->assertFalse($esito['checked']);
    }

    public function test_una_busta_p7m_malformata_non_passa_per_non_firmata(): void
    {
        $percorso = $this->cartella.'/rotta.p7m';
        file_put_contents($percorso, "\x30\x82rotto non e una busta valida");

        $esito = app(SignatureInspector::class)->inspect($percorso);

        /*
         * Dire che un documento firmato non lo è farebbe rifiutare un
         * documento valido: in dubbio si dice «non si può dire».
         */
        $this->assertNotFalse($esito['signed']);
    }
}
