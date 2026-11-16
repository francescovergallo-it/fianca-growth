<?php

namespace Tests\Feature\Branding;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Il nome del prodotto e i due soggetti giuridici non devono mai tornare nel
 * codice.
 *
 * Qui ci sono due soggetti distinti e vanno tenuti distinti:
 *   - lo STUDIO che eroga il servizio al cliente finale
 *     (`config/owner_company.php`): intestazione dei documenti, riferimento
 *     per il cliente;
 *   - il TITOLARE DEL SOFTWARE che sviluppa la piattaforma
 *     (`config/fianca.php` → `software_owner`): attribuzione discreta.
 *
 * Il test verifica che entrambi arrivino dalla configurazione, non da stringhe
 * scritte nelle pagine: il giorno in cui la piattaforma serve un secondo
 * studio, cambiare il `.env` deve bastare.
 */
class ProductBrandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_pagina_di_login_mostra_nome_e_tagline_dalla_configurazione(): void
    {
        config([
            'fianca.product.name' => 'Nome Prodotto Di Prova',
            'fianca.product.tagline' => 'Tagline di prova',
        ]);

        $response = $this->get(route('login'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('product.name', 'Nome Prodotto Di Prova')
            ->where('product.tagline', 'Tagline di prova')
        );
    }

    public function test_le_pagine_ricevono_i_due_soggetti_separati(): void
    {
        config([
            'fianca.software_owner.name' => 'Titolare Software Spa',
            'owner_company.display_name' => 'Studio Di Prova Srl',
        ]);

        $user = User::factory()->admin()->create([
            'must_change_password' => false,
        ]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            // Chi sviluppa il software.
            ->where('softwareOwner.name', 'Titolare Software Spa')
            // Chi eroga il servizio: soggetto diverso, prop diversa.
            ->where('ownerCompany.display_name', 'Studio Di Prova Srl')
        );
    }

    public function test_il_titolo_html_usa_il_nome_applicazione_configurato(): void
    {
        config(['app.name' => 'Applicazione Di Prova']);

        $response = $this->get(route('login'));

        $response->assertOk();
        $response->assertSee('Applicazione Di Prova', escape: false);
    }

    /**
     * Nessun dato dello studio o del titolare del software scritto a mano.
     *
     * La ragione non è estetica: una ragione sociale o una partita IVA
     * incollata in una pagina finisce nei documenti di un altro studio senza
     * che nessuno se ne accorga.
     */
    public function test_nessun_dato_societario_hardcoded_nelle_pagine(): void
    {
        $vietati = [
            'PAN 4A',
            'Piattaforma 4A',
            'P.A.N. srls',
            'P.A.N. Srls',
            '03288020732',   // partita IVA dello studio
            'TA-205724',     // numero REA
            '66OZKW1',       // codice SDI
            'pansrls.direzione@pec.it',
            'www.pan4a.it',
        ];

        $cartelle = [
            base_path('resources/js'),
            base_path('resources/views'),
        ];

        $violazioni = [];

        foreach ($cartelle as $cartella) {
            foreach (File::allFiles($cartella) as $file) {
                $contenuto = (string) File::get($file->getPathname());

                foreach ($vietati as $ago) {
                    if (str_contains($contenuto, $ago)) {
                        $violazioni[] = sprintf(
                            '%s contiene "%s"',
                            str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname()),
                            $ago
                        );
                    }
                }
            }
        }

        $this->assertSame([], $violazioni, implode("\n", array_merge(
            ['Dati societari scritti a mano: usare config/owner_company.php o config/fianca.php.'],
            $violazioni
        )));
    }

    /**
     * L'attribuzione del software esiste come partial riusabile e viene
     * inclusa in tutti i documenti stampabili.
     */
    public function test_i_documenti_stampabili_includono_lattribuzione_software(): void
    {
        $partial = base_path('resources/views/partials/software-footer.blade.php');

        $this->assertFileExists($partial);

        $documenti = array_merge(
            File::glob(base_path('resources/views/exports/*.blade.php')) ?: [],
            [base_path('resources/views/pdf/interventions/report.blade.php')]
        );

        $this->assertNotEmpty($documenti, 'Nessun documento stampabile trovato.');

        foreach ($documenti as $documento) {
            $this->assertStringContainsString(
                'partials.software-footer',
                (string) File::get($documento),
                basename($documento).' non include il piè di pagina del software.'
            );
        }
    }

    /**
     * I campi non confermati restano vuoti e non vengono mostrati: meglio
     * un'informazione assente che una inventata su un documento fiscale.
     */
    public function test_i_campi_non_configurati_non_vengono_mostrati(): void
    {
        config([
            'fianca.product.name' => 'Prodotto Di Prova',
            'fianca.software_owner.name' => 'Titolare Software Spa',
            'owner_company.website_url' => '',
            'owner_company.personal_website_url' => '',
        ]);

        $html = view('partials.software-footer')->render();

        $this->assertStringContainsString('Prodotto Di Prova', $html);
        $this->assertStringContainsString('Titolare Software Spa', $html);
        // Nessun separatore orfano né indirizzo vuoto quando i siti non sono
        // configurati.
        $this->assertStringNotContainsString('·', $html);

        // Senza titolare del software configurato il piè di pagina tace del
        // tutto: non si attribuisce il software a nessuno per riempire lo
        // spazio.
        config([
            'fianca.product.name' => '',
            'fianca.software_owner.name' => '',
        ]);

        $this->assertSame('', trim(view('partials.software-footer')->render()));
    }
}
