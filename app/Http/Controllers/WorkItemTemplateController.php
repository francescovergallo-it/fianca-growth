<?php

namespace App\Http\Controllers;

use App\Models\GrantProgram;
use App\Models\WorkItemTemplate;
use App\Services\Work\WorkItemTemplateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * I modelli di attività: quelli di un bando, e i generici dello studio.
 *
 * Chi può scriverli: **chi vede l'intero portafoglio** — supervisore e
 * amministratore. Non è il catalogo del bando, che è dato normativo e resta
 * all'admin: qui si descrive **come lavora lo studio**, e lo sa chi distribuisce
 * e verifica il lavoro.
 */
class WorkItemTemplateController extends Controller
{
    public function __construct(private readonly WorkItemTemplateService $templates) {}

    /**
     * I modelli generici dello studio.
     *
     * Hanno una pagina propria perché non appartengono a nessun bando: sono
     * quello che si usa quando il bando non ha attività sue, cioè quasi
     * sempre all'inizio.
     */
    public function index(Request $request): Response
    {
        $this->authorizeSupervision($request);

        return Inertia::render('Work/Templates', [
            'templates' => $this->templates->listFor(null)
                ->map(fn (WorkItemTemplate $t): array => [
                    'id' => $t->id,
                    'title' => $t->title,
                    'description' => $t->description,
                    'category' => $t->category,
                    'weight' => $t->weight,
                    'days_before_reference' => $t->days_before_reference,
                    'sort_order' => $t->sort_order,
                    'is_active' => $t->is_active,
                    'uses' => $this->templates->usesOf($t),
                ])->values()->all(),
        ]);
    }

    public function store(Request $request, ?GrantProgram $grantProgram = null): RedirectResponse
    {
        $this->authorizeSupervision($request);

        $this->templates->create($this->validated($request), $grantProgram);

        return back()->with('success', 'Attività aggiunta ai modelli.');
    }

    public function update(Request $request, WorkItemTemplate $workItemTemplate): RedirectResponse
    {
        $this->authorizeSupervision($request);

        $this->templates->update($workItemTemplate, $this->validated($request, parziale: true));

        /*
         * Si dice cosa NON è cambiato.
         *
         * Il peso e i giorni nuovi valgono per le pratiche successive: le
         * attività già generate restano dove sono, perché sono lavoro di
         * qualcuno con una scadenza su cui si è organizzato. Senza dirlo, si
         * crederebbe di aver spostato le scadenze in corso.
         */
        return back()->with(
            'success',
            'Modello aggiornato. Le attività già generate non si spostano: '
            .'vale dalle prossime pratiche.'
        );
    }

    public function destroy(Request $request, WorkItemTemplate $workItemTemplate): RedirectResponse
    {
        $this->authorizeSupervision($request);

        $usi = $this->templates->usesOf($workItemTemplate);
        $esito = $this->templates->remove($workItemTemplate);

        if ($esito === 'deactivated') {
            return back()->with('success', sprintf(
                'Modello disattivato invece di cancellato: %d attività già create '
                .'lo usano, e cancellandolo le loro scadenze smetterebbero di seguire '
                .'la data di riferimento. Non genererà più niente di nuovo.',
                $usi
            ));
        }

        return back()->with('success', 'Modello eliminato.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $parziale = false): array
    {
        $obbligatorio = $parziale ? 'sometimes' : 'required';

        return $request->validate([
            'title' => [$obbligatorio, 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'category' => ['nullable', 'string', 'max:60'],

            /*
             * Il peso è un numero intero da 1 a 100.
             *
             * Zero vorrebbe dire «non pesa», e un'attività che non pesa non
             * sposta l'avanzamento nemmeno quando si chiude: la pratica
             * resterebbe ferma mentre qualcuno lavora.
             */
            'weight' => [$obbligatorio, 'integer', 'min:1', 'max:100'],

            // Giorni PRIMA della data di riferimento: zero è il giorno stesso.
            'days_before_reference' => [$obbligatorio, 'integer', 'min:0', 'max:730'],

            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['nullable', 'boolean'],
        ], [], [
            'title' => 'titolo',
            'weight' => 'peso',
            'days_before_reference' => 'giorni di anticipo',
        ]);
    }

    private function authorizeSupervision(Request $request): void
    {
        $user = $request->user();

        abort_unless($user !== null && ($user->role?->seesFullPortfolio() ?? false), 403);
    }
}
