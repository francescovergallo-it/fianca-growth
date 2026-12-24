<?php

namespace App\Http\Controllers\ClientArea;

use App\Http\Controllers\Controller;
use App\Http\Resources\ClientArea\ApplicationSummaryResource;
use App\Http\Resources\ClientArea\CompassResource;
use App\Http\Resources\ClientArea\RequiredDocumentResource;
use App\Models\GrantApplication;
use App\Services\ClientArea\ClientClassificationService;
use App\Services\ClientArea\ClientReportingView;
use App\Services\Grants\CompassService;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantPhaseService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Dettaglio di una pratica, lato cliente.
 *
 * La pratica si cerca SEMPRE filtrando su `client_id` dell'utente: non si
 * carica con route binding e poi si verifica, perché un `findOrFail` seguito
 * da un controllo è una riga che qualcuno può dimenticare. Qui la query non
 * può restituire la pratica di un altro.
 */
class ApplicationController extends Controller
{
    public function __construct(
        private readonly CompassService $compass,
        private readonly GrantApplicationService $applications,
        private readonly ClientReportingView $reporting,
        private readonly ClientClassificationService $classification,
        private readonly GrantPhaseService $phases,
    ) {}

    public function show(Request $request, int $application): Response
    {
        $user = $request->user();

        /*
         * Il filtro è nella QUERY, non in un controllo successivo.
         *
         * `findOrFail($id)` seguito da `abort_unless($model->client_id === ...)`
         * funziona identicamente, ma è una riga separata che si può
         * dimenticare aggiungendo un metodo nuovo. Qui la pratica di un altro
         * cliente semplicemente non esiste.
         */
        $model = GrantApplication::query()
            ->where('client_id', $user->client_id)
            ->whereKey($application)
            ->with([
                'program:id,name,funding_entity',
                'statusHistory',
            ])
            ->firstOrFail();

        // Le scadenze dei documenti passano senza che nessuno tocchi la
        // pratica: ricontrollarle qui evita di dire al cliente che un
        // requisito è a posto quando la visura è scaduta ieri.
        $this->applications->refreshDocumentStatuses($model);

        // Da qui in poi la pratica ha SOLO i documenti delle fasi aperte: tutto
        // quello che la pagina legge passa da questa relazione.
        $model->setRelation(
            'documents',
            $model->openDocuments()->with(['documentType', 'clientDocument', 'requirement'])->get()
        );

        return Inertia::render('ClientArea/Application', [
            'application' => (new ApplicationSummaryResource($model))->resolve(),

            // Timeline con le descrizioni per il cliente.
            'timeline' => $model->statusHistory
                ->sortBy('changed_at')
                ->map(fn ($change): array => [
                    'label' => $change->to_status->clientLabel(),
                    'description' => $change->to_status->clientDescription(),
                    'changed_at' => $change->changed_at->toDateString(),
                ])
                ->values()
                ->all(),

            'documents' => RequiredDocumentResource::collection($model->documents)->resolve(),

            'phases' => $this->openPhases($model),

            'compass' => (new CompassResource($this->compass->forApplication($model)))->resolve(),

            /*
             * Le fatture si mostrano e si caricano solo da quando la pratica è
             * ammessa: prima di allora non c'è un piano su cui imputarle, e il
             * cliente che carica una fattura in istruttoria si aspetta che
             * valga per la rendicontazione quando invece non vale.
             */
            'canUploadInvoices' => $model->status->isGranted(),
            'expenses' => $model->status->isGranted()
                ? ExpenseController::payloadFor($model)
                : [],

            /*
             * La rendicontazione, tradotta per l'impresa.
             *
             * Solo da pratica ammessa, come le fatture: prima non ci sono
             * acquisti da documentare. Il payload è scritto campo per campo in
             * ClientReportingView: note interne, confidenze e dati di firma non
             * hanno una chiave, quindi non escono.
             */
            'reporting' => $model->status->isGranted()
                ? $this->reporting->forApplication($model)
                : null,

            /*
             * La classificazione da parte dell'impresa (§5.3): solo a
             * interruttore acceso, e solo da pratica ammessa come le fatture.
             */
            'classification' => $this->classification->enabled() && $model->status->isGranted()
                ? [
                    'plan' => $this->classification->planChoices($model),
                    'questions' => $this->classification->questionsFor($model, (int) $user->client_id),
                ]
                : null,

            'nextStep' => $this->nextStep($model),
        ]);
    }

    /**
     * Le fasi aperte, senza nominare quelle future.
     *
     * Una fase ancora vuota si dice, invece di lasciare la pagina muta: il
     * cliente non deve chiedersi se gli manca qualcosa.
     *
     * @return array<int, array<string, mixed>>
     */
    private function openPhases(GrantApplication $application): array
    {
        return collect($this->phases->overview($application))
            ->where('open', true)
            ->map(fn (array $phase): array => [
                'label' => $phase['label'],
                'description' => $phase['client_description'],
                'mandatory' => $phase['mandatory'],
                'mandatory_satisfied' => $phase['mandatory_satisfied'],
                'message' => match (true) {
                    $phase['total'] > 0 => null,
                    $phase['configured'] => 'Per questa fase non servono documenti da parte vostra.',
                    default => 'Stiamo preparando l\'elenco dei documenti di questa fase. Per ora non dovete fare niente.',
                },
            ])
            ->values()
            ->all();
    }

    /**
     * Il prossimo passo, detto al cliente.
     *
     * Una frase, non un elenco di stati: «cosa devo fare adesso» è l'unica
     * domanda a cui questa pagina deve rispondere senza far scorrere.
     */
    private function nextStep(GrantApplication $application): ?string
    {
        $missing = $application->documents
            ->filter(fn ($document): bool => $document->blocksProgress())
            ->map(fn ($document): string => $document->displayTitle())
            ->values()
            ->all();

        if ($missing !== []) {
            return sprintf(
                'Ci servono questi documenti per andare avanti: %s.',
                implode(', ', $missing)
            );
        }

        if ($application->status->isGranted()) {
            return 'Mano a mano che arrivano le fatture degli acquisti, caricatele qui con la prova del pagamento.';
        }

        // Nessuna azione richiesta: si dice, invece di lasciare la pagina
        // muta. Il silenzio il cliente lo legge come «qualcosa non va».
        return null;
    }
}
