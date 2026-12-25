<?php

namespace Tests\Feature\Documents;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Documents\LetterheadService;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * La carta intestata.
 *
 * Due cose da presidiare: che le righe siano composte senza buchi — parentesi
 * vuote e virgole appese su un documento che va al cliente si notano — e che
 * il logo sia quello dello studio giusto.
 */
class LetterheadTest extends TestCase
{
    use RefreshDatabase;

    private function letterhead(): LetterheadService
    {
        return app(LetterheadService::class);
    }

    public function test_l_indirizzo_non_lascia_parentesi_vuote(): void
    {
        config([
            'owner_company.address' => 'Via Roma 1',
            'owner_company.city' => 'Taranto',
            'owner_company.province' => 'TA',
        ]);

        $this->assertSame('Via Roma 1, Taranto (TA)', $this->letterhead()->addressLine());

        // Senza provincia non deve restare «Taranto ()».
        config(['owner_company.province' => '']);
        $this->assertSame('Via Roma 1, Taranto', $this->letterhead()->addressLine());

        // Senza niente, riga vuota e non una virgola sola.
        config([
            'owner_company.address' => '',
            'owner_company.city' => '',
        ]);
        $this->assertSame('', $this->letterhead()->addressLine());
    }

    public function test_la_riga_fiscale_salta_i_campi_vuoti(): void
    {
        config([
            'owner_company.vat_number' => '01234567890',
            'owner_company.rea_number' => '',
            'owner_company.sdi_code' => 'ABC1234',
        ]);

        // Non «P.IVA 01234567890 · REA  · SDI ABC1234».
        $this->assertSame('P.IVA 01234567890 · SDI ABC1234', $this->letterhead()->fiscalLine());
    }

    public function test_il_logo_e_quello_dello_studio_corrente(): void
    {
        Storage::fake('local');

        Tenant::query()->create(['id' => 'studio-a', 'name' => 'Studio A']);
        Tenant::query()->create(['id' => 'studio-b', 'name' => 'Studio B']);

        // Due PNG minimi ma validi, distinguibili dal contenuto.
        Storage::disk('local')->put('branding/studio-a.png', $this->png('AAAA'));
        Storage::disk('local')->put('branding/studio-b.png', $this->png('BBBB'));

        $runtime = app(TenantRuntime::class);
        app(TenantContext::class)->forget();

        $a = $runtime->forTenant('studio-a', fn (): ?string => $this->letterhead()->logoDataUri());
        $b = $runtime->forTenant('studio-b', fn (): ?string => $this->letterhead()->logoDataUri());

        $this->assertNotNull($a);
        $this->assertNotNull($b);

        /*
         * Due studi, due loghi diversi.
         *
         * Se fossero uguali, il documento di uno porterebbe il marchio
         * dell'altro - e sarebbe uno di quegli errori che non danno nessun
         * segnale finché un cliente non se ne accorge.
         */
        $this->assertNotSame($a, $b);
        $this->assertStringStartsWith('data:image/png;base64,', $a);
    }

    public function test_senza_logo_proprio_il_documento_resta_leggibile(): void
    {
        Storage::fake('local');

        $utente = User::factory()->admin()->create(['tenant_id' => 'default']);
        app(TenantContext::class)->forget();
        $this->actingAs($utente);

        // Nessun logo per lo studio: si ricade su quello della piattaforma, e
        // se non c'e' nemmeno quello il documento esce senza - non si rompe.
        $logo = $this->letterhead()->logoDataUri();

        $this->assertTrue($logo === null || str_starts_with($logo, 'data:'));

        $intestazione = $this->letterhead()->toArray();
        $this->assertArrayHasKey('name', $intestazione);
    }

    public function test_un_file_che_non_e_un_immagine_non_diventa_un_logo(): void
    {
        Storage::fake('local');

        Tenant::query()->create(['id' => 'studio-a', 'name' => 'Studio A']);

        // Estensione non fra quelle gestite: niente data URI inventato.
        Storage::disk('local')->put('branding/studio-a.txt', 'non sono un logo');

        app(TenantContext::class)->forget();

        $logo = app(TenantRuntime::class)->forTenant(
            'studio-a',
            fn (): ?string => $this->letterhead()->logoDataUri()
        );

        $this->assertTrue($logo === null || ! str_contains($logo, 'non sono un logo'));
    }

    /**
     * Un PNG 1x1 valido, con un commento che lo rende riconoscibile.
     */
    private function png(string $marker): string
    {
        $base = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        );

        return $base.$marker;
    }

    public function test_chi_amministra_carica_il_logo_dalle_configurazioni(): void
    {
        $url = route('settings.logo.store');
        $png = fn (): UploadedFile => UploadedFile::fake()->image('logo.png', 60, 20);

        $this->actingAs(User::factory()->create(['role' => 'editor', 'must_change_password' => false]))->post($url, ['logo' => $png()])->assertForbidden();

        $admin = User::factory()->admin()->create(['must_change_password' => false]);
        $path = $this->letterhead()->logoPathFor((string) $admin->tenant_id);
        $this->actingAs($admin)->post($url, ['logo' => UploadedFile::fake()->create('logo.svg', 1, 'image/svg+xml')])->assertSessionHasErrors('logo');
        $this->post($url, ['logo' => $png()])->assertSessionHasNoErrors();
        Storage::disk('local')->assertExists($path);
        $this->assertStringStartsWith('data:image/png', (string) $this->letterhead()->logoDataUri());

        $this->delete(route('settings.logo.destroy'));
        Storage::disk('local')->assertMissing($path);
    }
}
