<?php

namespace Tests\Feature\Drive;

use App\Models\Client;
use App\Services\Drive\GoogleDriveAudit;
use App\Services\Drive\GoogleDriveBrowser;
use App\Services\Drive\GoogleDriveContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Drive condiviso: la decisione, non la chiamata.
 *
 * Con Google non si parla: i test verificano **cosa viene deciso** — quali
 * opzioni si producono, da quale radice si parte, se si impersona. È il motivo
 * per cui quella decisione è stata estratta in `GoogleDriveContext` invece di
 * restare ripetuta in nove punti: ripetuta non era verificabile, ed era già
 * stata dimenticata in due.
 *
 * Le due proprietà difese qui:
 *
 * 1. **con un Drive condiviso non si impersona nessuno.** L'impersonazione è
 *    la ragione per cui oggi i documenti dei clienti stanno nel Drive
 *    personale di una persona;
 * 2. **con l'id vuoto il comportamento è identico a prima.** Un passaggio in
 *    cui l'unica strada è avanti non è un passaggio.
 */
class SharedDriveTest extends TestCase
{
    use RefreshDatabase;

    private const DRIVE_ID = '0AORq5EjEDYtuUk9PVA';

    private function context(): GoogleDriveContext
    {
        return app(GoogleDriveContext::class);
    }

    private function sharedMode(): GoogleDriveContext
    {
        config([
            'services.google_drive.shared_drive_id' => self::DRIVE_ID,
            'services.google_drive.impersonated_user' => 'francesco@esempio.it',
        ]);

        return $this->context();
    }

    private function personalMode(): GoogleDriveContext
    {
        config([
            'services.google_drive.shared_drive_id' => null,
            'services.google_drive.impersonated_user' => 'francesco@esempio.it',
        ]);

        return $this->context();
    }

    // ------------------------------------------------------------------
    // L'impersonazione
    // ------------------------------------------------------------------

    /**
     * Con un Drive condiviso NON si impersona, anche se l'indirizzo c'è.
     *
     * Il service account accede come sé stesso, in quanto membro del Drive.
     * Impersonare un utente che di quel Drive non è membro farebbe rispondere
     * 404 a tutto, e sembrerebbe un errore del codice.
     */
    public function test_con_un_drive_condiviso_non_si_impersona(): void
    {
        $context = $this->sharedMode();

        $this->assertTrue($context->usesSharedDrive());
        $this->assertNull($context->impersonatedUser());
    }

    public function test_senza_drive_condiviso_si_impersona_come_prima(): void
    {
        $context = $this->personalMode();

        $this->assertFalse($context->usesSharedDrive());
        $this->assertSame('francesco@esempio.it', $context->impersonatedUser());
    }

    /**
     * Un indirizzo vuoto non diventa un'impersonazione.
     *
     * Il default della configurazione era un indirizzo concreto: togliere la
     * variabile dal `.env` non toglieva l'impersonazione, la riportava a
     * quell'indirizzo. Il passaggio sembrava fatto e non lo era.
     */
    public function test_un_indirizzo_vuoto_non_impersona(): void
    {
        foreach ([null, '', '   '] as $valore) {
            config([
                'services.google_drive.shared_drive_id' => null,
                'services.google_drive.impersonated_user' => $valore,
            ]);

            $this->assertNull($this->context()->impersonatedUser());
        }
    }

    /**
     * La configurazione non contiene un indirizzo di riserva.
     *
     * Prima `impersonated_user` aveva come default `francescovergallo@pan4a.it`:
     * togliere la variabile dal `.env` non toglieva l'impersonazione, la
     * riportava a quell'indirizzo. Il passaggio al Drive condiviso sembrava
     * fatto e non lo era.
     *
     * Si verifica il **sorgente** e non il valore risolto, perché `env()`
     * legge il `.env` della macchina su cui girano i test: leggere il valore
     * misurerebbe l'ambiente, non la scelta.
     */
    public function test_la_configurazione_non_ha_un_indirizzo_di_riserva(): void
    {
        $sorgente = (string) file_get_contents(base_path('config/services.php'));

        $this->assertStringContainsString(
            "'impersonated_user' => env('GOOGLE_DRIVE_IMPERSONATED_USER')",
            $sorgente,
            'env() per l\'impersonazione deve essere senza valore di riserva.'
        );

        $this->assertDoesNotMatchRegularExpression(
            "/GOOGLE_DRIVE_IMPERSONATED_USER'\\s*,/",
            $sorgente,
            'C\'è ancora un indirizzo di riserva per l\'impersonazione.'
        );
    }

    // ------------------------------------------------------------------
    // Le opzioni per l'API
    // ------------------------------------------------------------------

    /**
     * Le letture che elencano file restringono la ricerca al Drive condiviso.
     *
     * Senza `corpora` + `driveId` l'API cerca nel Drive personale del service
     * account, che è vuoto: non trova niente e non dà errore.
     */
    public function test_le_ricerche_sono_ristrette_al_drive_condiviso(): void
    {
        $opzioni = $this->sharedMode()->listOptions(['q' => 'qualcosa']);

        $this->assertTrue($opzioni['supportsAllDrives']);
        $this->assertTrue($opzioni['includeItemsFromAllDrives']);
        $this->assertSame('drive', $opzioni['corpora']);
        $this->assertSame(self::DRIVE_ID, $opzioni['driveId']);
        // Quello che il chiamante passa non si perde.
        $this->assertSame('qualcosa', $opzioni['q']);
    }

    public function test_senza_drive_condiviso_le_ricerche_non_si_restringono(): void
    {
        $opzioni = $this->personalMode()->listOptions();

        $this->assertTrue($opzioni['supportsAllDrives']);
        $this->assertTrue($opzioni['includeItemsFromAllDrives']);
        $this->assertArrayNotHasKey('corpora', $opzioni);
        $this->assertArrayNotHasKey('driveId', $opzioni);
    }

    /**
     * Le operazioni su un singolo file portano solo `supportsAllDrives`.
     *
     * `corpora` e `driveId` valgono per le ricerche e l'API li **rifiuta**
     * qui: mandarli farebbe fallire creazioni e download con un errore che
     * non nomina il parametro.
     */
    public function test_le_operazioni_su_un_file_non_portano_corpora(): void
    {
        $opzioni = $this->sharedMode()->fileOptions(['alt' => 'media']);

        $this->assertTrue($opzioni['supportsAllDrives']);
        $this->assertArrayNotHasKey('corpora', $opzioni);
        $this->assertArrayNotHasKey('driveId', $opzioni);
        $this->assertSame('media', $opzioni['alt']);
    }

    /**
     * `supportsAllDrives` c'è in entrambe le modalità.
     *
     * È il flag che mancava nei due `files->create` dell'uploader: senza, in
     * un Drive condiviso navigare e scaricare funziona e **caricare** risponde
     * 404 — l'errore si vedrebbe dal primo cliente che allega una fattura.
     */
    public function test_le_scritture_dichiarano_sempre_il_supporto_ai_drive(): void
    {
        $this->assertTrue($this->sharedMode()->fileOptions()['supportsAllDrives']);
        $this->assertTrue($this->personalMode()->fileOptions()['supportsAllDrives']);
    }

    /**
     * Nessuno dei tre service costruisce più quelle opzioni a mano.
     *
     * È il test che impedisce la regressione: una riga nuova che scrive
     * `'supportsAllDrives' => true` da sé è una riga che un domani si
     * dimentica di aggiornare.
     */
    public function test_i_service_non_costruiscono_le_opzioni_a_mano(): void
    {
        foreach ([
            'app/Services/Drive/GoogleDriveBrowser.php',
            'app/Services/Drive/GoogleDriveUploader.php',
            'app/Services/Drive/GoogleDriveVisuraFetcher.php',
        ] as $file) {
            $sorgente = (string) file_get_contents(base_path($file));

            $this->assertStringNotContainsString(
                "'supportsAllDrives' => true",
                $sorgente,
                $file.' costruisce le opzioni a mano invece di passare da GoogleDriveContext.'
            );

            $this->assertStringNotContainsString(
                "config('services.google_drive.impersonated_user')",
                $sorgente,
                $file.' legge l\'impersonazione dalla configurazione invece che dal contesto: '
                    .'con un Drive condiviso non si deve impersonare.'
            );
        }
    }

    // ------------------------------------------------------------------
    // La radice e le origini navigabili
    // ------------------------------------------------------------------

    /**
     * Con un Drive condiviso la navigazione parte da dentro quel Drive.
     *
     * Partire da `root` mostrerebbe il Drive personale del service account,
     * che è vuoto.
     */
    public function test_la_radice_e_il_drive_condiviso(): void
    {
        $this->assertSame(self::DRIVE_ID, $this->sharedMode()->rootId());
        $this->assertSame('root', $this->personalMode()->rootId());
    }

    /**
     * Le origini del Drive personale non si navigano in modalità condivisa.
     *
     * «Condivisi con me» e «Il mio computer» sono concetti del Drive
     * personale: lasciarli navigabili produrrebbe tab sempre vuoti, che
     * sembrano un guasto. E permettere di **selezionare** una cartella fuori
     * dal Drive condiviso rimetterebbe i documenti di un cliente nel posto da
     * cui li stiamo togliendo.
     */
    public function test_le_origini_del_drive_personale_sono_chiuse(): void
    {
        $shared = $this->sharedMode();

        $this->assertTrue($shared->allowsSource('shared_drives'));

        foreach (['my_drive', 'shared_with_me', 'computers'] as $origine) {
            $this->assertFalse($shared->allowsSource($origine), $origine.' non deve essere navigabile.');
        }
    }

    public function test_senza_drive_condiviso_tutte_le_origini_restano(): void
    {
        $personale = $this->personalMode();

        foreach (['my_drive', 'shared_drives', 'shared_with_me', 'computers'] as $origine) {
            $this->assertTrue($personale->allowsSource($origine), $origine.' deve restare navigabile.');
        }
    }

    /**
     * Il browser rifiuta un'origine non ammessa senza chiamare Google.
     *
     * Il controllo sta prima della costruzione del client: una richiesta
     * manipolata non deve nemmeno arrivare all'API.
     */
    public function test_il_browser_rifiuta_un_origine_non_ammessa(): void
    {
        $this->sharedMode();

        $this->assertSame(
            [],
            app(GoogleDriveBrowser::class)->browse('folder', null, null, 'shared_with_me')
        );
    }

    // ------------------------------------------------------------------
    // L'elenco dei riferimenti
    // ------------------------------------------------------------------

    /**
     * Le colonne dichiarate nell'audit esistono tutte.
     *
     * L'elenco è scritto a mano di proposito — una ricerca automatica per nome
     * salterebbe la prima colonna chiamata diversamente — e questo test è il
     * prezzo: se una colonna viene rinominata, il comando non la salta in
     * silenzio.
     */
    public function test_le_colonne_dichiarate_nell_audit_esistono(): void
    {
        foreach (GoogleDriveAudit::SOURCES as $tabella => $meta) {
            $this->assertTrue(
                Schema::hasTable($tabella),
                'Tabella inesistente nell\'audit: '.$tabella
            );

            foreach ($meta['columns'] as $colonna) {
                $this->assertTrue(
                    Schema::hasColumn($tabella, $colonna),
                    sprintf('Colonna inesistente: %s.%s', $tabella, $colonna)
                );
            }

            if ($meta['name'] !== null) {
                $this->assertTrue(
                    Schema::hasColumn($tabella, $meta['name']),
                    sprintf('Colonna del nome inesistente: %s.%s', $tabella, $meta['name'])
                );
            }
        }
    }

    /**
     * Nessuna colonna che contiene un id di Drive resta fuori dall'audit.
     *
     * È il controllo complementare: senza, una colonna nuova non verrebbe
     * verificata e i suoi riferimenti si romperebbero in silenzio al
     * passaggio al Drive condiviso.
     */
    public function test_nessuna_colonna_di_drive_resta_fuori_dall_audit(): void
    {
        $dichiarate = [];

        foreach (GoogleDriveAudit::SOURCES as $tabella => $meta) {
            foreach ($meta['columns'] as $colonna) {
                $dichiarate[] = $tabella.'.'.$colonna;
            }
        }

        $trovate = [];

        foreach (Schema::getTables() as $tabella) {
            $nome = $tabella['name'];

            foreach (Schema::getColumnListing($nome) as $colonna) {
                if (! str_contains($colonna, 'drive')) {
                    continue;
                }

                // Gli URL e gli stati non sono id: non si verificano.
                if (str_ends_with($colonna, '_file_id') || str_ends_with($colonna, '_folder_id')) {
                    $trovate[] = $nome.'.'.$colonna;
                }
            }
        }

        $mancanti = array_diff($trovate, $dichiarate);

        $this->assertSame(
            [],
            array_values($mancanti),
            'Colonne con un id di Drive non dichiarate in GoogleDriveAudit::SOURCES: '
            .implode(', ', $mancanti)
        );
    }

    public function test_i_riferimenti_salvati_vengono_elencati(): void
    {
        $client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda con cartella',
            'company_size' => 'micro',
            'google_drive_folder_id' => 'cartella-123',
        ]);

        Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda senza cartella',
            'company_size' => 'micro',
        ]);

        $riferimenti = app(GoogleDriveAudit::class)->references();

        $righe = array_values(array_filter(
            $riferimenti,
            fn (array $r): bool => $r['table'] === 'clients'
        ));

        // Solo quella con la cartella: una colonna vuota non è un riferimento.
        $this->assertCount(1, $righe);
        $this->assertSame($client->id, $righe[0]['id']);
        $this->assertSame('Azienda con cartella', $righe[0]['name']);
        $this->assertSame('cartella-123', $righe[0]['drive_id']);
    }

    // ------------------------------------------------------------------
    // Il comando
    // ------------------------------------------------------------------

    /**
     * Il comando dichiara l'impersonazione.
     *
     * Finché è attiva, i documenti dei clienti stanno nel Drive personale di
     * una persona. Non è un dettaglio di configurazione: è il rischio che
     * questo comando esiste per chiudere, e va detto ogni volta.
     */
    public function test_il_comando_dichiara_l_impersonazione(): void
    {
        $this->personalMode();

        [$esito, $output] = $this->runDriveCheck();

        $this->assertSame(0, $esito);
        $this->assertStringContainsString('Drive personale', $output);
        $this->assertStringContainsString('Impersonazione attiva', $output);
        $this->assertStringContainsString('francesco@esempio.it', $output);
    }

    /**
     * In modalità Drive condiviso l'avviso sull'impersonazione non compare.
     *
     * È il segnale che il passaggio è avvenuto: finché quell'avviso c'è, i
     * documenti stanno ancora nel Drive personale di qualcuno.
     */
    public function test_in_modalita_condivisa_l_avviso_sparisce(): void
    {
        $this->sharedMode();

        [, $output] = $this->runDriveCheck();

        $this->assertStringContainsString('Drive condiviso', $output);
        $this->assertStringNotContainsString('Impersonazione attiva', $output);
    }

    /**
     * Senza `--full` non si chiama Google.
     *
     * La verifica dei singoli id è una chiamata per id: su un archivio vero
     * sono centinaia, e farle di default a ogni esecuzione consumerebbe la
     * quota dell'API.
     */
    public function test_senza_full_il_comando_non_chiama_google(): void
    {
        $this->personalMode();

        Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda con cartella',
            'company_size' => 'micro',
            'google_drive_folder_id' => 'cartella-123',
        ]);

        [$esito, $output] = $this->runDriveCheck();

        $this->assertSame(0, $esito);
        $this->assertStringContainsString('aggiungi --full', $output);
        // Il riepilogo c'è comunque: dice quanti riferimenti esistono senza
        // interrogarli.
        $this->assertStringContainsString('Totale: 1 riferimenti', $output);
    }

    /**
     * Senza riferimenti il comando lo dice e non propone la verifica.
     */
    public function test_senza_riferimenti_il_comando_lo_dice(): void
    {
        $this->personalMode();

        [$esito, $output] = $this->runDriveCheck();

        $this->assertSame(0, $esito);
        $this->assertStringContainsString('Nessun riferimento', $output);
        $this->assertStringNotContainsString('aggiungi --full', $output);
    }

    /**
     * «API non abilitata» non si confonde con «non hai i permessi».
     *
     * Google risponde 403 in entrambi i casi, ma gli interventi sono due,
     * in due posti diversi, e spesso li fanno due persone diverse: uno è
     * condividere il Drive, l'altro è accendere l'API nella console. Tradotto
     * male, il messaggio manda a ricontrollare una condivisione che è già
     * giusta - e la prima volta e' successo davvero.
     *
     * Si verifica per riflessione perché l'alternativa sarebbe chiamare
     * Google: qui si difende la **traduzione**, non la chiamata.
     */
    public function test_api_non_abilitata_non_si_confonde_con_un_permesso(): void
    {
        $metodo = new \ReflectionMethod(GoogleDriveAudit::class, 'readableError');

        $apiSpenta = $metodo->invoke(app(GoogleDriveAudit::class), new \RuntimeException(
            '{"error":{"code":403,"message":"Google Drive API has not been used in '
            .'project 1029501407831 before or it is disabled.","status":"PERMISSION_DENIED"}}'
        ));

        $this->assertStringContainsString('non è abilitata', $apiSpenta);
        $this->assertStringContainsString('console', $apiSpenta);
        $this->assertStringNotContainsString('permessi', $apiSpenta);

        // Il 403 «normale» continua a parlare di permessi.
        $permessoNegato = $metodo->invoke(app(GoogleDriveAudit::class), new \RuntimeException(
            '{"error":{"code":403,"message":"The user does not have sufficient permissions."}}'
        ));

        $this->assertStringContainsString('permessi', $permessoNegato);
    }

    /**
     * L'output si cattura con `Artisan::call`.
     *
     * `$this->artisan()` non registra ciò che passa da `warn()`, e l'avviso
     * sull'impersonazione è proprio un `warn()`: un test che non lo vede
     * passerebbe anche se l'avviso sparisse.
     *
     * @return array{0: int, 1: string}
     */
    private function runDriveCheck(array $options = []): array
    {
        $esito = Artisan::call('fianca:drive-check', $options);

        return [$esito, Artisan::output()];
    }
}
