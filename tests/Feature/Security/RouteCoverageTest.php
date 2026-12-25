<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\EnsureProjectAccess;
use App\Models\ActionPlan;
use App\Models\Client;
use App\Models\ClientOperator;
use App\Models\ClientUserAssignment;
use App\Models\DigitalChannel;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Intervention;
use App\Models\ProcessMap;
use App\Models\Project;
use App\Models\ProjectContractUpload;
use App\Models\ProjectGrantChecklist;
use App\Models\ProjectOrgChart;
use App\Models\TechCensus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Isolamento tra clienti su TUTTE le rotte registrate.
 *
 * Il test non elenca a mano gli endpoint: li enumera da Route::getRoutes().
 * Se qualcuno aggiunge domani una rotta con {project} o {client} senza
 * proteggerla, questo test fallisce da solo.
 *
 * Scenario: due aziende, A e B. Le risorse usate nelle richieste sono SEMPRE
 * quelle di B. Ci si aspetta che nessuno fra
 *   - l'editor assegnato solo ad A,
 *   - il viewer assegnato solo ad A,
 *   - l'utente cliente di A,
 *   - l'utente senza ruolo
 * riesca a toccarle.
 */
class RouteCoverageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Parametri di rotta che identificano una risorsa appartenente a un
     * cliente. Devono coincidere con quelli sorvegliati da
     * App\Http\Middleware\EnsureProjectAccess: se qui ne manca uno, il test
     * non lo controlla e il middleware non lo sa.
     *
     * @var array<int, string>
     */
    private const PARAMETRI_RISORSA = ['project', 'client', 'grantApplication'];

    private Client $clientA;

    private Client $clientB;

    private Project $projectB;

    private GrantProgram $grantProgram;

    /** @var array<string, int|string> */
    private array $paramsB = [];

    private User $admin;

    private User $editorA;

    private User $viewerA;

    private User $clientUserA;

    private User $pending;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->clientA = $this->makeClient('Azienda A');
        $this->clientB = $this->makeClient('Azienda B');

        // Un solo bando condiviso: il catalogo non appartiene a un cliente.
        $this->grantProgram = GrantProgram::query()->create([
            'name' => 'Bando per il test di copertura',
            'slug' => 'bando-copertura',
        ]);

        $this->projectB = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->clientB->id,
            'name' => 'Commessa di B',
        ]);

        $this->paramsB = $this->makeChildrenOf($this->projectB, $this->clientB);

        $this->admin = User::factory()->admin()->create();
        $this->editorA = User::factory()->editor()->create();
        $this->viewerA = User::factory()->viewer()->create();
        $this->clientUserA = User::factory()->clientUser($this->clientA->id)->create();
        $this->pending = User::factory()->withoutRole()->create();

        foreach ([$this->editorA, $this->viewerA] as $user) {
            ClientUserAssignment::query()->create([
                'user_id' => $user->id,
                'client_id' => $this->clientA->id,
                'assigned_by' => $this->admin->id,
            ]);
        }
    }

    /**
     * Controllo strutturale: nessuna rotta con {project} o {client} può
     * esistere senza il middleware che verifica la visibilità.
     */
    public function test_ogni_rotta_con_project_o_client_passa_dal_middleware_di_accesso(): void
    {
        $scoperte = [];

        foreach ($this->resourceRoutes() as $route) {
            $middleware = $route->gatherMiddleware();

            if (! in_array('resource.access', $middleware, true)) {
                $scoperte[] = $route->methods()[0].' '.$route->uri().' ('.($route->getName() ?? 'senza nome').')';
            }
        }

        $this->assertSame(
            [],
            $scoperte,
            "Queste rotte espongono una risorsa tramite ID nell'URL senza passare da 'resource.access':\n- "
            .implode("\n- ", $scoperte)
            ."\nAggiungile al gruppo protetto in routes/web.php."
        );
    }

    /**
     * L'elenco dei parametri sorvegliati deve coincidere fra questo test e il
     * middleware.
     *
     * Senza questo controllo, aggiungere un parametro al middleware e
     * dimenticarlo qui — o viceversa — lascerebbe un buco silenzioso: il test
     * resterebbe verde senza controllare la risorsa nuova.
     */
    public function test_i_parametri_sorvegliati_coincidono_con_il_middleware(): void
    {
        $reflection = new \ReflectionClass(EnsureProjectAccess::class);

        /** @var array<string, class-string> $guarded */
        $guarded = $reflection->getConstant('GUARDED_PARAMETERS');

        $this->assertEqualsCanonicalizing(
            self::PARAMETRI_RISORSA,
            array_keys($guarded),
            'I parametri sorvegliati dal middleware e quelli controllati da questo test divergono.'
        );
    }

    public function test_ogni_rotta_con_project_o_client_richiede_autenticazione(): void
    {
        $scoperte = [];

        foreach ($this->resourceRoutes() as $route) {
            if (! in_array('auth', $route->gatherMiddleware(), true)) {
                $scoperte[] = $route->methods()[0].' '.$route->uri();
            }
        }

        $this->assertSame([], $scoperte, 'Rotte su risorse raggiungibili senza autenticazione: '.implode(', ', $scoperte));
    }

    public function test_il_test_copre_un_numero_plausibile_di_rotte(): void
    {
        // Guardia contro un filtro che per errore non seleziona nulla:
        // renderebbe verdi i test successivi senza provare niente.
        $this->assertGreaterThan(
            40,
            count($this->resourceRoutes()),
            'Il filtro delle rotte con risorsa non sta selezionando gli endpoint attesi.'
        );
    }

    public function test_editor_assegnato_ad_a_non_tocca_le_risorse_di_b(): void
    {
        $this->assertNessunAccesso($this->editorA, 'editor assegnato solo ad A');
    }

    public function test_viewer_assegnato_ad_a_non_tocca_le_risorse_di_b(): void
    {
        $this->assertNessunAccesso($this->viewerA, 'viewer assegnato solo ad A');
    }

    public function test_utente_cliente_di_a_non_tocca_le_risorse_di_b(): void
    {
        $this->assertNessunAccesso($this->clientUserA, 'utente cliente di A');
    }

    public function test_utente_senza_ruolo_non_arriva_da_nessuna_parte(): void
    {
        $this->assertNessunAccesso($this->pending, 'utente senza ruolo', [302]);
    }

    /**
     * Rotte in POST che il viewer può usare pur essendo di sola lettura,
     * perché non modificano i dati del cliente:
     * - i preset dei filtri scrivono sul profilo dell'utente stesso;
     * - l'export PDF degli interventi è POST solo per via del payload ed è
     *   un export di singola commessa, ammesso al viewer (scelta del
     *   committente: export singoli sì, massivi no).
     *
     * @var array<int, string>
     */
    private const SCRITTURE_AMMESSE_AL_VIEWER = [
        'projects.actions-board.preset.save',
        'projects.interventions.export-pdf',

        // Il simulatore di variazione: POST per il corpo della richiesta, ma
        // NON salva niente. E' una domanda, non una decisione (27/11/2026).
        'grant-applications.dossier.variation.simulate',
        'grant-applications.dossier.purchase.simulate',

        // «Visualizza come cliente»: accende una vista in sola lettura.
        'clients.preview.start',
    ];

    public function test_il_viewer_non_puo_scrivere_nemmeno_sui_propri_clienti(): void
    {
        $projectA = Project::query()->create([
            'tenant_id' => 'default',
            'client_id' => $this->clientA->id,
            'name' => 'Commessa di A',
        ]);

        $paramsA = $this->makeChildrenOf($projectA, $this->clientA);
        $fallimenti = [];

        foreach ($this->resourceRoutes() as $route) {
            $method = $this->primaryMethod($route);

            // Solo rotte di scrittura.
            if (in_array($method, ['GET', 'HEAD'], true)) {
                continue;
            }

            if (in_array((string) $route->getName(), self::SCRITTURE_AMMESSE_AL_VIEWER, true)) {
                continue;
            }

            $url = $this->buildUrl($route, $projectA, $this->clientA, $paramsA);

            if ($url === null) {
                continue;
            }

            $status = $this->actingAs($this->viewerA)
                ->call($method, $url)
                ->getStatusCode();

            if ($status !== 403) {
                $fallimenti[] = $method.' '.$route->uri().' -> '.$status;
            }
        }

        $this->assertSame(
            [],
            $fallimenti,
            "Il viewer ha superato il controllo su rotte di scrittura:\n- ".implode("\n- ", $fallimenti)
        );
    }

    public function test_l_admin_invece_raggiunge_le_risorse_di_b(): void
    {
        // Controprova: se tutto desse 403 a prescindere, i test sopra
        // sarebbero verdi senza dimostrare nulla.
        $this->actingAs($this->admin)
            ->get(route('projects.show', $this->projectB))
            ->assertOk();

        $this->actingAs($this->admin)
            ->get(route('clients.show', $this->clientB))
            ->assertOk();
    }

    /**
     * @param  array<int, int>  $statusAggiuntiviAmmessi
     */
    private function assertNessunAccesso(User $user, string $descrizione, array $statusAggiuntiviAmmessi = []): void
    {
        $ammessi = array_merge([403, 404], $statusAggiuntiviAmmessi);
        $fallimenti = [];

        foreach ($this->resourceRoutes() as $route) {
            $method = $this->primaryMethod($route);
            $url = $this->buildUrl($route, $this->projectB, $this->clientB, $this->paramsB);

            if ($url === null) {
                continue;
            }

            $status = $this->actingAs($user)->call($method, $url)->getStatusCode();

            if (! in_array($status, $ammessi, true)) {
                $fallimenti[] = $method.' '.$route->uri().' -> '.$status;
            }
        }

        $this->assertSame(
            [],
            $fallimenti,
            "Accessi non bloccati per {$descrizione} sulle risorse di un altro cliente:\n- "
            .implode("\n- ", $fallimenti)
        );
    }

    /**
     * Rotte che espongono una risorsa tramite ID nell'URL.
     *
     * @return array<int, RoutingRoute>
     */
    private function resourceRoutes(): array
    {
        $routes = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            $esponeRisorsa = false;

            foreach (self::PARAMETRI_RISORSA as $parametro) {
                if (str_contains($uri, '{'.$parametro.'}')) {
                    $esponeRisorsa = true;

                    break;
                }
            }

            if (! $esponeRisorsa) {
                continue;
            }

            $routes[] = $route;
        }

        return $routes;
    }

    private function primaryMethod(RoutingRoute $route): string
    {
        $methods = array_values(array_diff($route->methods(), ['HEAD']));

        return $methods[0] ?? 'GET';
    }

    /**
     * Compone l'URL sostituendo ogni parametro con una risorsa reale.
     * Ritorna null se la rotta usa un parametro che il test non conosce:
     * in quel caso il controllo strutturale resta comunque attivo.
     *
     * @param  array<string, int|string>  $childParams
     */
    private function buildUrl(RoutingRoute $route, Project $project, Client $client, array $childParams): ?string
    {
        $uri = $route->uri();

        preg_match_all('/\{(\w+)\??\}/', $uri, $matches);

        foreach ($matches[1] as $param) {
            $value = match ($param) {
                'project' => $project->id,
                'client' => $client->id,
                default => $childParams[$param] ?? null,
            };

            if ($value === null) {
                return null;
            }

            $uri = preg_replace('/\{'.$param.'\??\}/', (string) $value, $uri);
        }

        return '/'.ltrim((string) $uri, '/');
    }

    /**
     * Crea un figlio reale per ogni parametro di rotta annidato, così che il
     * route model binding risolva e la risposta dipenda dall'autorizzazione,
     * non da un 404 per record inesistente.
     *
     * @return array<string, int|string>
     */
    private function makeChildrenOf(Project $project, Client $client): array
    {
        $actionPlan = ActionPlan::query()->create([
            'project_id' => $project->id,
            'title' => 'Azione '.$project->id,
            'priority' => 'medium',
            'status' => 'planned',
        ]);

        $checklist = ProjectGrantChecklist::query()->create([
            'project_id' => $project->id,
            'document_name' => 'Documento '.$project->id,
            'status' => 'todo',
        ]);

        $contractUpload = ProjectContractUpload::query()->create([
            'project_id' => $project->id,
            'original_filename' => 'contratto.pdf',
            'storage_path' => 'contract-plans/contratto-'.$project->id.'.pdf',
            'mime_type' => 'application/pdf',
            'processing_status' => 'completed',
        ]);

        $techCensus = TechCensus::query()->create([
            'project_id' => $project->id,
            'tool_category' => 'crm',
            'tool_name' => 'Strumento '.$project->id,
        ]);

        $digitalChannel = DigitalChannel::query()->create([
            'project_id' => $project->id,
            'channel_type' => 'website',
        ]);

        $process = ProcessMap::query()->create([
            'project_id' => $project->id,
            'area' => 'direzione',
            'name' => 'Processo '.$project->id,
        ]);

        $orgChart = ProjectOrgChart::query()->create([
            'project_id' => $project->id,
            'original_filename' => 'organigramma.png',
            'storage_path' => 'org-charts/organigramma-'.$project->id.'.png',
            'mime_type' => 'image/png',
        ]);

        $operator = ClientOperator::query()->create([
            'client_id' => $client->id,
            'full_name' => 'Operatore '.$client->id,
        ]);

        $intervention = Intervention::query()->create([
            'project_id' => $project->id,
            'title' => 'Intervento '.$project->id,
            'body' => 'Corpo intervento',
        ]);

        // La pratica è una risorsa del cliente come le altre: serve
        // nell'elenco perché gli URL con {grantApplication} si risolvano su
        // una pratica REALE dell'azienda B.
        $grantApplication = GrantApplication::query()->create([
            'tenant_id' => 'default',
            'client_id' => $client->id,
            'grant_program_id' => $this->grantProgram->id,
            'code' => 'Pratica di '.$client->company_name,
        ]);

        return [
            'grantApplication' => $grantApplication->id,
            'actionPlan' => $actionPlan->id,
            'checklist' => $checklist->id,
            'contractUpload' => $contractUpload->id,
            'techCensus' => $techCensus->id,
            'digitalChannel' => $digitalChannel->id,
            'process' => $process->id,
            'orgChart' => $orgChart->id,
            'operator' => $operator->id,
            'intervention' => $intervention->id,
        ];
    }

    private function makeClient(string $name): Client
    {
        return Client::query()->create([
            'tenant_id' => 'default',
            'company_name' => $name,
            'company_size' => 'micro',
        ]);
    }
}
