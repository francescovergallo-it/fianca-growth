<?php

namespace Tests\Feature\Mail;

use App\Enums\AlertType;
use App\Enums\RuleSeverity;
use App\Mail\AlertDigestMail;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Intervention;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Email e PDF generati davvero: con l'invio simulato una vista rotta non si vede.
 */
class RenderedViewsTest extends TestCase
{
    use RefreshDatabase;

    public function test_il_riepilogo_si_genera_con_e_senza_scadenza_e_con_scadenza_passata(): void
    {
        $this->travelTo('2027-03-10 08:00');
        $alert = fn (string $message, ?string $due): Alert => (new Alert)->forceFill([
            'type' => AlertType::cases()[0], 'severity' => RuleSeverity::cases()[0], 'staff_message' => $message, 'due_date' => $due,
        ]);

        $html = (new AlertDigestMail(User::factory()->create(), collect([
            $alert('Senza scadenza', null), $alert('Futura', '2027-03-20'), $alert('Passata', '2027-03-01'),
        ])))->render();

        foreach (['Senza scadenza', 'Futura', 'Passata', 'Scadenza: 20/03/2027</em>', 'Scadenza: 01/03/2027 — già passata</em>'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertSame(2, substr_count($html, 'Scadenza: '));
        $this->assertStringNotContainsString('@endif', $html);
    }

    public function test_il_report_degli_interventi_si_scarica(): void
    {
        Storage::fake('local');
        $client = Client::query()->create(['company_name' => 'Azienda di prova', 'company_size' => 'micro']);
        $project = Project::query()->create(['client_id' => $client->id, 'name' => 'Commessa di prova']);
        Intervention::query()->create([
            'project_id' => $project->id, 'sequence_number' => 1, 'priority_level' => 1, 'functional_area' => 'Vendite',
            'area_code' => 'V', 'title' => 'Primo intervento', 'body' => 'Testo.', 'status' => 'confirmed',
        ]);

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('projects.interventions.export-pdf', $project), ['report_name' => 'Report', 'client_name' => 'Azienda di prova'])
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_tutte_le_viste_diventano_php_valido(): void
    {
        foreach (File::allFiles(resource_path('views')) as $view) {
            if (str_ends_with($view->getFilename(), '.blade.php')) {
                token_get_all(Blade::compileString($view->getContents()), TOKEN_PARSE);
                $this->addToAssertionCount(1);
            }
        }
    }
}
