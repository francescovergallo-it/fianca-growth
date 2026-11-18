<?php

namespace Tests\Feature\Grants;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Migrazione dei dati: commesse collegate a un bando → pratiche.
 *
 * È la parte più rischiosa della fase 3: gira una volta su dati reali e, se
 * sbaglia, sbaglia su tutto. I test qui sotto non verificano «la migrazione
 * funziona», verificano le tre proprietà che permettono di rimediare:
 *
 * 1. è idempotente — rieseguirla non duplica;
 * 2. è reversibile in modo mirato — il rollback non tocca le pratiche
 *    inserite a mano;
 * 3. non distrugge l'originale — le colonne vecchie restano leggibili.
 *
 * La migrazione viene invocata direttamente, non tramite `artisan migrate`,
 * perché RefreshDatabase l'ha già eseguita su un database vuoto.
 */
class ProjectToApplicationMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = __DIR__
        .'/../../../database/migrations/2026_11_16_110200_migrate_projects_to_grant_applications.php';

    private function migration(): object
    {
        return require self::MIGRATION;
    }

    /**
     * Ricrea la situazione precedente alla fase 3: una commessa con bando,
     * importi e checklist, senza pratica.
     *
     * @return array{client_id: int, program_id: int, project_id: int, checklist_id: int}
     */
    /**
     * I valori di `projectStatus` sono quelli dell'enum a database
     * (`draft|active|paused|completed|archived`). Scriverne altri passava solo
     * su SQLite, che non applica gli enum, e faceva sembrare corretta una
     * mappatura che su dati veri non si sarebbe mai attivata.
     */
    private function legacyData(string $projectStatus = 'active'): array
    {
        $clientId = DB::table('clients')->insertGetId([
            'tenant_id' => 'default',
            'company_name' => 'Azienda storica',
            'company_size' => 'micro',
            'is_multi_site' => false,
            'sites_count' => 1,
            'ai_processing_consent' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $programId = DB::table('grant_programs')->insertGetId([
            'name' => 'Bando storico',
            'slug' => 'bando-storico',
            'is_active' => true,
            'aid_scheme' => 'not_applicable',
            'status' => 'open',
            'validation_state' => 'da_validare',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $projectId = DB::table('projects')->insertGetId([
            'tenant_id' => 'default',
            'client_id' => $clientId,
            'name' => 'Commessa MiniPIA 2026',
            'current_phase' => 'analisi',
            'status' => $projectStatus,
            'visura_sync_status' => 'idle',
            'grant_practice_analysis_status' => 'idle',
            'grant_reference_id' => $programId,
            'total_investment_amount' => 250000,
            'cig_code' => 'CIG-12345',
            'final_reporting_due_date' => '2027-06-30',
            'start_date' => '2026-01-15',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $checklistId = DB::table('project_grant_checklists')->insertGetId([
            'project_id' => $projectId,
            'document_name' => 'Visura camerale',
            'description' => 'Visura aggiornata',
            'status' => 'done',
            'due_date' => '2026-03-01',
            'delivered_at' => '2026-02-20',
            'google_drive_file_id' => 'drive-abc',
            'google_drive_file_url' => 'https://drive.example/abc',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'client_id' => $clientId,
            'program_id' => $programId,
            'project_id' => $projectId,
            'checklist_id' => $checklistId,
        ];
    }

    public function test_una_commessa_con_bando_diventa_una_pratica(): void
    {
        $legacy = $this->legacyData();

        $this->migration()->up();

        $application = DB::table('grant_applications')
            ->where('migrated_from_project_id', $legacy['project_id'])
            ->first();

        $this->assertNotNull($application);
        $this->assertSame($legacy['client_id'], (int) $application->client_id);
        $this->assertSame($legacy['program_id'], (int) $application->grant_program_id);
        $this->assertSame($legacy['project_id'], (int) $application->project_id);

        // Mappatura degli importi e dei riferimenti.
        $this->assertSame(250000.0, (float) $application->planned_investment_amount);
        $this->assertSame('CIG-12345', $application->cig);
        $this->assertStringContainsString('2027-06-30', (string) $application->final_reporting_due_date);
        $this->assertSame('Commessa MiniPIA 2026', $application->code);
    }

    /**
     * Una pratica dichiarata «ammessa» a torto farebbe partire controlli di
     * rendicontazione su una domanda mai inviata: lo stato dedotto resta
     * sempre un passo indietro.
     */
    public function test_lo_stato_dedotto_e_prudente(): void
    {
        $this->legacyData('active');
        $this->migration()->up();

        $this->assertSame(
            'in_preparazione',
            DB::table('grant_applications')->value('status')
        );
    }

    public function test_una_commessa_chiusa_diventa_una_pratica_chiusa(): void
    {
        $this->legacyData('completed');
        $this->migration()->up();

        $this->assertSame('chiusa', DB::table('grant_applications')->value('status'));
    }

    /**
     * Lo storico parte dal passaggio di migrazione: senza, la pratica
     * sembrerebbe ferma da sempre e il motore di avvisi la segnalerebbe a
     * torto.
     */
    public function test_la_pratica_migrata_ha_una_riga_di_storico(): void
    {
        $this->legacyData();
        $this->migration()->up();

        $applicationId = DB::table('grant_applications')->value('id');

        $history = DB::table('grant_application_status_history')
            ->where('grant_application_id', $applicationId)
            ->get();

        $this->assertCount(1, $history);
        $this->assertNull($history->first()->from_status);
    }

    public function test_le_checklist_diventano_documenti_della_pratica(): void
    {
        $legacy = $this->legacyData();

        $this->migration()->up();

        $document = DB::table('grant_application_documents')
            ->where('migrated_from_checklist_id', $legacy['checklist_id'])
            ->first();

        $this->assertNotNull($document);
        $this->assertSame('Visura camerale', $document->title);
        $this->assertSame('provided', $document->status);

        // Il riferimento al file su Drive è l'unico puntatore esistente:
        // perderlo renderebbe il documento irrintracciabile.
        $this->assertSame('drive-abc', $document->google_drive_file_id);
        $this->assertSame('https://drive.example/abc', $document->google_drive_file_url);

        // La fase dedotta è dichiarata nella nota, perché è un'ipotesi.
        $this->assertStringContainsString('verificare', (string) $document->note);
    }

    /**
     * Se il nome della checklist corrisponde a un tipo in catalogo, il
     * documento nasce classificato e può beneficiare del riuso.
     */
    public function test_una_checklist_riconosciuta_viene_classificata(): void
    {
        $typeId = DB::table('document_types')->insertGetId([
            'code' => 'visura_camerale',
            'name' => 'Visura camerale',
            'is_base_document' => true,
            'requires_year' => false,
            'sort_order' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->legacyData();
        $this->migration()->up();

        $this->assertSame(
            $typeId,
            (int) DB::table('grant_application_documents')->value('document_type_id')
        );
    }

    public function test_una_checklist_non_riconosciuta_resta_senza_tipo(): void
    {
        $legacy = $this->legacyData();

        DB::table('project_grant_checklists')
            ->where('id', $legacy['checklist_id'])
            ->update(['document_name' => 'Allegato richiesto a voce dalla Regione']);

        $this->migration()->up();

        $this->assertNull(DB::table('grant_application_documents')->value('document_type_id'));
    }

    public function test_rieseguire_la_migrazione_non_duplica_nulla(): void
    {
        $this->legacyData();

        $this->migration()->up();
        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(1, DB::table('grant_applications')->count());
        $this->assertSame(1, DB::table('grant_application_documents')->count());
        $this->assertSame(1, DB::table('grant_application_status_history')->count());
    }

    /**
     * Il rollback deve togliere solo ciò che ha creato: se cancellasse tutto,
     * un `migrate:rollback` distruggerebbe il lavoro fatto dopo la migrazione.
     */
    public function test_il_rollback_non_tocca_le_pratiche_inserite_a_mano(): void
    {
        $legacy = $this->legacyData();
        $this->migration()->up();

        // Pratica aperta a mano dopo la migrazione.
        $manuale = DB::table('grant_applications')->insertGetId([
            'tenant_id' => 'default',
            'client_id' => $legacy['client_id'],
            'grant_program_id' => $legacy['program_id'],
            'code' => 'Pratica inserita a mano',
            'status' => 'richiesta',
            'migrated_from_project_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(2, DB::table('grant_applications')->count());

        $this->migration()->down();

        $residue = DB::table('grant_applications')->get();

        $this->assertCount(1, $residue);
        $this->assertSame($manuale, (int) $residue->first()->id);
    }

    /**
     * Le colonne vecchie restano: se la mappatura si rivelasse sbagliata su
     * un dato reale, l'originale deve essere ancora leggibile.
     */
    public function test_le_colonne_originali_restano_intatte(): void
    {
        $legacy = $this->legacyData();

        $this->migration()->up();

        $project = DB::table('projects')->where('id', $legacy['project_id'])->first();

        $this->assertSame($legacy['program_id'], (int) $project->grant_reference_id);
        $this->assertSame(250000.0, (float) $project->total_investment_amount);
        $this->assertSame('CIG-12345', $project->cig_code);

        // E la checklist originale non viene cancellata.
        $this->assertSame(1, DB::table('project_grant_checklists')->count());
    }

    public function test_le_commesse_senza_bando_non_generano_pratiche(): void
    {
        $clientId = DB::table('clients')->insertGetId([
            'tenant_id' => 'default',
            'company_name' => 'Azienda senza bandi',
            'company_size' => 'micro',
            'is_multi_site' => false,
            'sites_count' => 1,
            'ai_processing_consent' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('projects')->insert([
            'tenant_id' => 'default',
            'client_id' => $clientId,
            'name' => 'Commessa solo 4A',
            'current_phase' => 'analisi',
            'status' => 'active',
            'visura_sync_status' => 'idle',
            'grant_practice_analysis_status' => 'idle',
            'grant_reference_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->migration()->up();

        $this->assertSame(0, DB::table('grant_applications')->count());
    }

    /**
     * Una commessa eliminata (soft delete) non deve risorgere come pratica
     * attiva.
     */
    public function test_le_commesse_eliminate_vengono_ignorate(): void
    {
        $legacy = $this->legacyData();

        DB::table('projects')
            ->where('id', $legacy['project_id'])
            ->update(['deleted_at' => now()]);

        $this->migration()->up();

        $this->assertSame(0, DB::table('grant_applications')->count());
    }
}
