<?php

namespace Tests\Feature\Grants;

use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\InvestmentPlanVersion;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\InvestmentPlanService;
use Database\Seeders\DocumentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Piano investimenti e varianti.
 *
 * La proprietà che conta: il piano non si sovrascrive. In rendicontazione va
 * dimostrato lo scostamento rispetto al piano APPROVATO dall'ente; se a
 * database restasse solo l'ultima modifica, quel confronto sarebbe
 * impossibile e nessuno saprebbe più cosa conteneva la domanda presentata.
 */
class InvestmentPlanTest extends TestCase
{
    use RefreshDatabase;

    private GrantProgram $program;

    private Client $client;

    private User $admin;

    private GrantApplication $application;

    private GrantExpenseCategory $prod;

    private GrantExpenseCategory $inn;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->client = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda di prova',
            'company_size' => 'micro',
        ]);

        $this->program = GrantProgram::factory()->create(['name' => 'Bando di prova']);

        $this->prod = $this->program->expenseCategories()->create([
            'code' => 'PROD',
            'name' => 'Investimento produttivo',
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $this->inn = $this->program->expenseCategories()->create([
            'code' => 'INN',
            'name' => 'Innovazione',
            'min_share_percent' => 10,
            'counts_toward_threshold' => true,
            'threshold_group' => 'innovazione_marketing',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->application = app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id,
            'grant_program_id' => $this->program->id,
            'code' => 'PRA-001',
        ], $this->admin);
    }

    private function plans(): InvestmentPlanService
    {
        return app(InvestmentPlanService::class);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function items(float $prod = 90000, float $inn = 10000): array
    {
        return [
            [
                'grant_expense_category_id' => $this->prod->id,
                'description' => 'Macchinario',
                'planned_amount' => $prod,
            ],
            [
                'grant_expense_category_id' => $this->inn->id,
                'description' => 'Sviluppo software',
                'planned_amount' => $inn,
            ],
        ];
    }

    public function test_la_prima_versione_diventa_il_piano_vigente(): void
    {
        $version = $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $this->items(),
            actor: $this->admin,
        );

        $this->assertSame(1, $version->version_number);
        $this->assertTrue($version->is_current);
        $this->assertFalse($version->is_draft);
        $this->assertSame(100000.0, $version->totalPlanned());
        $this->assertSame(2, $version->items()->count());

        $this->assertSame(
            $version->id,
            $this->plans()->currentVersion($this->application)?->id
        );
    }

    /**
     * Il cuore della fase: una variante NON sovrascrive. Entrambe le versioni
     * restano leggibili.
     */
    public function test_una_variante_crea_una_versione_nuova_senza_cancellare(): void
    {
        $prima = $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $this->items(),
            actor: $this->admin,
        );

        $seconda = $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_VARIANT,
            items: $this->items(70000, 30000),
            actor: $this->admin,
            reason: 'Il macchinario preventivato non è più disponibile.',
        );

        $this->assertSame(2, $this->application->planVersions()->count());

        $prima->refresh();

        // La versione precedente resta, con le sue voci intatte.
        $this->assertFalse($prima->is_current);
        $this->assertSame(2, $prima->items()->count());
        $this->assertSame(100000.0, $prima->fresh()->loadMissing('items')->totalPlanned());

        $this->assertTrue($seconda->is_current);
        $this->assertSame(100000.0, $seconda->totalPlanned());
    }

    /**
     * Una variante senza motivazione, a mesi di distanza, non si ricostruisce.
     */
    public function test_una_variante_pretende_la_motivazione(): void
    {
        $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $this->items(),
            actor: $this->admin,
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/motivo della variante/i');

        $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_VARIANT,
            items: $this->items(70000, 30000),
            actor: $this->admin,
        );
    }

    public function test_una_sola_versione_resta_vigente(): void
    {
        $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $this->items(),
            actor: $this->admin,
        );

        $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_ADMITTED,
            items: $this->items(80000, 20000),
            actor: $this->admin,
        );

        $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_VARIANT,
            items: $this->items(60000, 40000),
            actor: $this->admin,
            reason: 'Rimodulazione concordata.',
        );

        $correnti = $this->application->planVersions()->where('is_current', true)->count();

        $this->assertSame(1, $correnti, 'Due versioni vigenti renderebbero ambiguo ogni confronto.');
    }

    /**
     * Da quando la domanda è partita, il piano si cambia con una variante:
     * modificarlo in loco perderebbe traccia di cosa era stato presentato.
     */
    public function test_dopo_la_presentazione_il_piano_non_si_modifica_in_loco(): void
    {
        $version = $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $this->items(),
            actor: $this->admin,
        );

        $this->application->update(['submitted_at' => now()->toDateString()]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/variante/i');

        $this->plans()->updateItems($version, $this->items(50000, 50000), $this->admin);
    }

    public function test_dopo_la_presentazione_non_nasce_un_altro_presentato(): void
    {
        $presented = $this->plans()->createVersion($this->application, InvestmentPlanVersion::KIND_SUBMITTED, $this->items(), $this->admin);
        $draft = $this->plans()->createVersion($this->application, InvestmentPlanVersion::KIND_SUBMITTED, $this->items(1, 2), $this->admin, isDraft: true);
        $this->application->update(['submitted_at' => now()->toDateString()]);
        $confirm = route('grant-applications.plan.confirm', [$this->application, $draft]);

        // Né a mano, né confermando una bozza da Excel, né senza motivo.
        $this->actingAs($this->admin)->post(route('grant-applications.plan.store', $this->application), ['kind' => 'submitted', 'items' => $this->items(5, 5)])->assertSessionHas('error');
        $this->post($confirm)->assertSessionHas('error');
        $this->post($confirm, ['kind' => 'variant'])->assertSessionHas('error');
        $this->assertTrue($presented->fresh()->is_current);

        $this->post($confirm, ['kind' => 'variant', 'reason' => 'Fornitore cambiato'])->assertSessionHas('success');
        $this->assertTrue($draft->fresh()->is_current);
        $this->assertSame(100000.0, $presented->fresh()->totalPlanned());
    }

    public function test_il_preventivo_collegato_resta_nella_variante_ed_e_dell_azienda(): void
    {
        $this->seed(DocumentTypeSeeder::class);
        $type = DocumentType::query()->firstOrFail();
        $document = fn (Client $client): ClientDocument => ClientDocument::query()->create([
            'tenant_id' => 'default', 'client_id' => $client->id, 'document_type_id' => $type->id, 'title' => 'Preventivo', 'version' => 1, 'is_current' => true,
            'disk' => 'local', 'path' => 'x/'.$client->id.'.pdf', 'original_filename' => 'preventivo.pdf', 'source' => ClientDocument::SOURCE_STAFF, 'verification_status' => 'verificato', 'scan_status' => 'non_eseguita',
        ]);
        $other = Client::query()->create(['tenant_id' => 'default', 'company_name' => 'Altra', 'company_size' => 'micro']);
        $save = fn (ClientDocument $quote, array $extra = []) => $this->actingAs($this->admin)->post(route('grant-applications.plan.store', $this->application), [
            'kind' => 'submitted', 'items' => [[...$this->items()[0], 'quote_document_id' => $quote->id, 'quote_reference' => 'N. 5']], ...$extra,
        ]);

        $save($document($other))->assertSessionHasErrors('items.0.quote_document_id');
        $save($document($this->client))->assertSessionHasNoErrors();

        $first = $this->application->planVersions()->sole()->items->sole();
        $save($document($this->client), ['kind' => 'variant', 'reason' => 'Prova', 'items' => [[...$this->items()[0], 'previous_item_id' => $first->id, 'quote_document_id' => $first->quote_document_id, 'quote_reference' => 'N. 5']]])->assertSessionHasNoErrors();
        $copy = $this->application->planVersions()->where('is_current', true)->sole()->items->sole();
        $this->assertSame([$first->quote_document_id, 'N. 5', $first->id], [$copy->quote_document_id, $copy->quote_reference, $copy->previous_item_id]);
    }

    public function test_prima_della_presentazione_il_piano_si_modifica(): void
    {
        $version = $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $this->items(),
            actor: $this->admin,
        );

        $this->plans()->updateItems($version, $this->items(50000, 50000), $this->admin);

        $this->assertSame(100000.0, $version->fresh()->loadMissing('items')->totalPlanned());
        $this->assertSame(1, $this->application->planVersions()->count());
    }

    /**
     * Una bozza da estrazione AI non è un piano: se diventasse subito il
     * riferimento della bussola, un'estrazione sbagliata falserebbe tutto
     * l'avanzamento.
     */
    public function test_una_bozza_non_diventa_il_piano_vigente(): void
    {
        $bozza = $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $this->items(),
            actor: $this->admin,
            source: InvestmentPlanVersion::SOURCE_AI,
            isDraft: true,
        );

        $this->assertTrue($bozza->is_draft);
        $this->assertFalse($bozza->is_current);
        $this->assertNull($this->plans()->currentVersion($this->application));
    }

    public function test_confermare_la_bozza_la_rende_vigente_con_responsabile(): void
    {
        $bozza = $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $this->items(),
            actor: $this->admin,
            source: InvestmentPlanVersion::SOURCE_AI,
            isDraft: true,
        );

        $confermata = $this->plans()->confirmDraft($bozza, $this->admin);

        $this->assertFalse($confermata->is_draft);
        $this->assertTrue($confermata->is_current);
        $this->assertSame($this->admin->id, $confermata->confirmed_by);
        $this->assertNotNull($confermata->confirmed_at);
    }

    public function test_una_bozza_vuota_non_si_conferma(): void
    {
        $bozza = $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: [],
            actor: $this->admin,
            isDraft: true,
        );

        $this->expectException(RuntimeException::class);
        $this->plans()->confirmDraft($bozza, $this->admin);
    }

    /**
     * Una versione confermata è un documento storico della pratica: non si
     * elimina.
     */
    public function test_solo_le_bozze_si_eliminano(): void
    {
        $version = $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $this->items(),
            actor: $this->admin,
        );

        $this->expectException(RuntimeException::class);
        $this->plans()->discardDraft($version);
    }

    public function test_il_confronto_mostra_le_differenze_per_capitolo(): void
    {
        $prima = $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $this->items(90000, 10000),
            actor: $this->admin,
        );

        $seconda = $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_VARIANT,
            items: $this->items(60000, 40000),
            actor: $this->admin,
            reason: 'Spostato budget su innovazione.',
        );

        $righe = collect($this->plans()->compare($prima, $seconda))->keyBy('category_code');

        $this->assertSame(-30000.0, $righe['PROD']['delta']);
        $this->assertSame(30000.0, $righe['INN']['delta']);
    }

    /**
     * Un capitolo che sparisce in una variante deve comparire nel confronto
     * con importo zero: altrimenti la riga svanirebbe e la differenza non si
     * vedrebbe.
     */
    public function test_un_capitolo_rimosso_compare_nel_confronto(): void
    {
        $prima = $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $this->items(90000, 10000),
            actor: $this->admin,
        );

        $seconda = $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_VARIANT,
            items: [[
                'grant_expense_category_id' => $this->prod->id,
                'description' => 'Macchinario',
                'planned_amount' => 100000,
            ]],
            actor: $this->admin,
            reason: 'Innovazione rinviata.',
        );

        $righe = collect($this->plans()->compare($prima, $seconda))->keyBy('category_code');

        $this->assertSame(10000.0, $righe['INN']['before']);
        $this->assertSame(0.0, $righe['INN']['after']);
        $this->assertSame(-10000.0, $righe['INN']['delta']);
    }

    /**
     * Un capitolo di un ALTRO bando sul piano farebbe calcolare le quote su
     * categorie estranee.
     */
    public function test_non_si_usa_un_capitolo_di_un_altro_bando(): void
    {
        $altroBando = GrantProgram::factory()->create(['name' => 'Altro bando']);

        $capitoloEstraneo = $altroBando->expenseCategories()->create([
            'code' => 'XXX',
            'name' => 'Capitolo estraneo',
            'is_active' => true,
        ]);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.plan.store', $this->application), [
                'kind' => InvestmentPlanVersion::KIND_SUBMITTED,
                'items' => [[
                    'grant_expense_category_id' => $capitoloEstraneo->id,
                    'description' => 'Voce sbagliata',
                    'planned_amount' => 1000,
                ]],
            ])
            ->assertSessionHasErrors('items.0.grant_expense_category_id');

        $this->assertSame(0, $this->application->planVersions()->count());
    }

    /**
     * Un fornitore di un'altra azienda non deve comparire sul piano di questa.
     */
    public function test_non_si_usa_il_fornitore_di_un_altro_cliente(): void
    {
        $altroCliente = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda B',
            'company_size' => 'micro',
        ]);

        $fornitoreAltrui = Supplier::query()->create([
            'tenant_id' => 'default',
            'client_id' => $altroCliente->id,
            'name' => 'Fornitore di B',
        ]);

        $this->actingAs($this->admin)
            ->post(route('grant-applications.plan.store', $this->application), [
                'kind' => InvestmentPlanVersion::KIND_SUBMITTED,
                'items' => [[
                    'grant_expense_category_id' => $this->prod->id,
                    'description' => 'Macchinario',
                    'planned_amount' => 1000,
                    'supplier_id' => $fornitoreAltrui->id,
                ]],
            ])
            ->assertSessionHasErrors('items.0.supplier_id');
    }

    /**
     * Deduplica per partita IVA: le fatture elettroniche scrivono la ragione
     * sociale ogni volta un po' diversa, e senza deduplica lo stesso
     * fornitore comparirebbe tre volte sulla bussola.
     */
    public function test_i_fornitori_si_deduplicano_per_partita_iva(): void
    {
        $primo = $this->plans()->findOrCreateSupplier($this->client->id, [
            'name' => 'ACME',
            'vat_number' => '03288020732',
        ], $this->admin);

        // Stessa P.IVA scritta con il prefisso nazionale e con spazi.
        $secondo = $this->plans()->findOrCreateSupplier($this->client->id, [
            'name' => 'ACME Srl Società Unipersonale',
            'vat_number' => 'IT 032 8802 0732',
        ], $this->admin);

        $this->assertSame($primo->id, $secondo->id);
        $this->assertSame(1, Supplier::query()->where('client_id', $this->client->id)->count());

        // Il nome più completo vince: le fatture a volte riportano solo una sigla.
        $this->assertSame('ACME Srl Società Unipersonale', $secondo->refresh()->name);
    }

    public function test_la_normalizzazione_della_partita_iva_e_prudente(): void
    {
        $this->assertSame('03288020732', Supplier::normalizeVatNumber('IT03288020732'));
        $this->assertSame('03288020732', Supplier::normalizeVatNumber('  03288020732 '));
        $this->assertSame('03288020732', Supplier::normalizeVatNumber('03.288.020.732'));
        $this->assertNull(Supplier::normalizeVatNumber(null));
        $this->assertNull(Supplier::normalizeVatNumber('   '));

        // Una partita IVA estera non italiana NON si decapita: «ITA123» non è
        // un prefisso nazionale seguito da 11 cifre.
        $this->assertSame('DE123456789', Supplier::normalizeVatNumber('DE123456789'));
    }

    /**
     * Lo stesso fornitore di due aziende diverse resta due anagrafiche: una
     * condivisa farebbe trasparire da chi compra un cliente verso l'altro.
     */
    public function test_lo_stesso_fornitore_di_due_clienti_resta_separato(): void
    {
        $altroCliente = Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => 'Azienda B',
            'company_size' => 'micro',
        ]);

        $a = $this->plans()->findOrCreateSupplier($this->client->id, [
            'name' => 'ACME',
            'vat_number' => '03288020732',
        ]);

        $b = $this->plans()->findOrCreateSupplier($altroCliente->id, [
            'name' => 'ACME',
            'vat_number' => '03288020732',
        ]);

        $this->assertNotSame($a->id, $b->id);
    }

    public function test_un_fornitore_senza_partita_iva_si_crea_comunque(): void
    {
        // Fornitore estero o persona fisica: la P.IVA può mancare, e più NULL
        // non violano l'indice unico.
        $primo = $this->plans()->findOrCreateSupplier($this->client->id, ['name' => 'Consulente A']);
        $secondo = $this->plans()->findOrCreateSupplier($this->client->id, ['name' => 'Consulente B']);

        $this->assertNotSame($primo->id, $secondo->id);
        $this->assertSame(2, Supplier::query()->where('client_id', $this->client->id)->count());
    }

    public function test_l_operatore_non_vede_il_piano_di_un_altro_cliente(): void
    {
        $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $this->items(),
            actor: $this->admin,
        );

        $editor = User::factory()->editor()->create(['must_change_password' => false]);

        // Nessuna assegnazione: non vede niente di questo cliente.
        $this->actingAs($editor)
            ->get(route('grant-applications.plan.index', $this->application))
            ->assertForbidden();
    }

    /**
     * Confrontare la versione di un'altra pratica mescolerebbe i piani di due
     * aziende.
     */
    public function test_non_si_confrontano_versioni_di_pratiche_diverse(): void
    {
        $miaVersione = $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $this->items(),
            actor: $this->admin,
        );

        $altraPratica = app(GrantApplicationService::class)->create([
            'client_id' => $this->client->id,
            'grant_program_id' => $this->program->id,
            'code' => 'PRA-002',
        ], $this->admin);

        $altraVersione = $this->plans()->createVersion(
            application: $altraPratica,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $this->items(),
            actor: $this->admin,
        );

        $this->actingAs($this->admin)
            ->get(route('grant-applications.plan.compare', $this->application).'?from='
                .$miaVersione->id.'&to='.$altraVersione->id)
            ->assertNotFound();
    }

    public function test_la_pagina_del_piano_mostra_la_versione_vigente(): void
    {
        $this->plans()->createVersion(
            application: $this->application,
            kind: InvestmentPlanVersion::KIND_SUBMITTED,
            items: $this->items(),
            actor: $this->admin,
        );

        $this->actingAs($this->admin)
            ->get(route('grant-applications.plan.index', $this->application))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Grants/Plan/Index')
                ->where('application.id', $this->application->id)
                ->has('versions', 1)
                ->has('categories', 2)
            );
    }
}
