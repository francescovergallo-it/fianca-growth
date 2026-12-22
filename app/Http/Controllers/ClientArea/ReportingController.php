<?php

namespace App\Http\Controllers\ClientArea;

use App\Enums\AlertType;
use App\Http\Controllers\Controller;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\IntegrationRequest;
use App\Models\Procurement;
use App\Rules\FourDigitYear;
use App\Services\Alerts\AlertEngine;
use App\Services\Documents\ClientDocumentService;
use App\Services\Grants\IntegrationRequestService;
use App\Services\Grants\VariationSimulator;
use App\Support\ItalianNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Le due cose che l'impresa segnala allo studio sulla rendicontazione.
 *
 * - **«Ho ricevuto una PEC»**: il termine per rispondere a un'integrazione
 *   decorre dalla ricezione, e se la PEC è arrivata all'impresa lo studio lo
 *   sa solo da qui. Ogni giorno di silenzio è un giorno tolto alla risposta;
 * - **«Posso cambiare questo acquisto?»**: chiesto *prima* di comprare. Dopo è
 *   tardi — un acquisto diverso dal previsto può richiedere una variazione da
 *   autorizzare, e comprarlo senza la può costare l'intera voce.
 *
 * In entrambi i casi la risposta la dà lo studio. Il simulatore gira, e il
 * suo esito va **allo studio** nell'avviso: mostrarlo al cliente come
 * «si può fare» trasformerebbe una simulazione in una decisione.
 *
 * Come nel resto dell'Area Cliente, pratica e acquisto si cercano filtrando
 * sull'azienda dell'utente nella query: quelli di un'altra non esistono.
 */
class ReportingController extends Controller
{
    public function __construct(
        private readonly AlertEngine $alerts,
        private readonly IntegrationRequestService $integrations,
        private readonly ClientDocumentService $documents,
        private readonly VariationSimulator $simulator,
    ) {}

    public function reportPec(Request $request, int $application): RedirectResponse
    {
        $user = $request->user();
        $pratica = $this->pratica($user->client_id, $application);

        $maxKb = (int) config('finanza.documents.max_file_size_kb', 20480);

        $dati = $request->validate([
            'received_at' => ['required', 'date', new FourDigitYear, 'before_or_equal:today'],
            'subject' => ['nullable', 'string', 'max:255'],
            'file' => ['nullable', 'file', 'max:'.$maxKb],
        ], [
            'received_at.required' => 'Indicate il giorno in cui è arrivata la PEC: il termine per rispondere decorre da lì.',
            'received_at.before_or_equal' => 'La data di arrivo non può essere nel futuro.',
        ]);

        try {
            $richiesta = DB::transaction(function () use ($dati, $pratica, $user, $request): IntegrationRequest {
                $pecId = null;

                /*
                 * La PEC si conserva se il cliente la carica, ma non si
                 * pretende.
                 *
                 * Chi la segnala dal telefono può non averla sottomano: rifiutare
                 * la segnalazione per un allegato mancante farebbe perdere
                 * proprio la data, che è la cosa che conta.
                 */
                if ($request->hasFile('file')) {
                    $tipo = DocumentType::query()->where('code', 'altro')->firstOrFail();

                    $pecId = $this->documents->store(
                        client: $pratica->client,
                        type: $tipo,
                        file: $request->file('file'),
                        data: ['title' => 'PEC dall\'ente ricevuta il '.Carbon::parse($dati['received_at'])->format('d/m/Y')],
                        actor: $user,
                        source: ClientDocument::SOURCE_CLIENT,
                    )->id;
                }

                return $this->integrations->create(
                    $pratica,
                    [
                        'received_at' => Carbon::parse($dati['received_at']),
                        'subject' => $dati['subject'] ?? null,
                        'pec_document_id' => $pecId,
                    ],
                    $user,
                    IntegrationRequest::ORIGIN_CLIENT,
                );
            });
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $this->alerts->raise(
            type: AlertType::ClientReportedPec,
            dedupeKey: 'client_pec:'.$richiesta->id,
            clientId: (int) $pratica->client_id,
            staffMessage: sprintf(
                "%s (%s) segnala una PEC dall'ente ricevuta il %s%s.%s\n\n"
                .'Il termine decorre dalla ricezione: registrare gli elementi richiesti e la scadenza.',
                $user->name,
                $pratica->client?->company_name,
                $richiesta->received_at->format('d/m/Y'),
                filled($richiesta->subject) ? ' — «'.$richiesta->subject.'»' : '',
                $richiesta->pec_document_id === null ? ' La PEC non è stata allegata.' : ''
            ),
            attributes: [
                'tenant_id' => $pratica->tenant_id ?? 'default',
                'grant_application_id' => $pratica->id,
                'assigned_to' => $pratica->owner_user_id,
                'client_message' => 'Grazie: abbiamo ricevuto la segnalazione della PEC e ce ne occupiamo noi.',
                'context' => [
                    'integration_request_id' => $richiesta->id,
                    'reported_by' => $user->id,
                ],
            ],
        );

        return back()->with('success', 'Grazie: abbiamo ricevuto la segnalazione. Vi diciamo noi che cosa serve.');
    }

    public function askVariation(Request $request, int $application, int $procurement): RedirectResponse
    {
        $user = $request->user();
        $pratica = $this->pratica($user->client_id, $application);

        $acquisto = Procurement::query()
            ->where('grant_application_id', $pratica->id)
            ->whereKey($procurement)
            ->with('planItem.version')
            ->firstOrFail();

        // L'importo stimato si scrive all'italiana, come gli altri.
        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), ['estimated_amount']));

        $dati = $request->validate([
            'change' => ['required', 'string', 'min:10', 'max:2000'],
            'estimated_amount' => ['nullable', 'numeric', 'min:0'],
        ], [
            'change.required' => 'Scrivete che cosa vorreste acquistare al posto di questo, e perché.',
            'change.min' => 'Qualche parola in più, per favore: ci serve capire che cosa cambia.',
        ]);

        /*
         * La simulazione si fa quando c'è una voce di piano su cui farla.
         *
         * Senza, si dice nell'avviso: un avviso senza simulazione che non lo
         * dichiara sembrerebbe un caso in cui il simulatore non ha trovato
         * niente.
         */
        $simulazione = null;
        $sintesi = 'Simulazione non eseguita: l\'acquisto non è collegato a una voce del piano.';

        if ($acquisto->planItem !== null) {
            $importo = isset($dati['estimated_amount'])
                ? min((float) $dati['estimated_amount'], (float) $acquisto->planItem->planned_amount)
                : (float) $acquisto->planItem->planned_amount;

            $simulazione = $this->simulator->simulate($pratica, $acquisto->planItem, $importo);
            $sintesi = $this->sintesi($simulazione);
        }

        $this->alerts->raise(
            type: AlertType::VariationQuestion,
            // Una per domanda: due domande sullo stesso acquisto sono due
            // domande, e la deduplica farebbe sparire la seconda.
            dedupeKey: 'variation_question:'.Str::ulid(),
            clientId: (int) $pratica->client_id,
            staffMessage: sprintf(
                "%s (%s) chiede se può cambiare l'acquisto «%s».\n\nCosa vorrebbe:\n%s%s\n\n%s",
                $user->name,
                $pratica->client?->company_name,
                $acquisto->description,
                trim($dati['change']),
                isset($dati['estimated_amount'])
                    ? sprintf("\nImporto stimato: %s €", number_format((float) $dati['estimated_amount'], 2, ',', '.'))
                    : '',
                $sintesi
            ),
            attributes: [
                'tenant_id' => $pratica->tenant_id ?? 'default',
                'grant_application_id' => $pratica->id,
                'assigned_to' => $pratica->owner_user_id,
                'client_message' => 'Abbiamo ricevuto la domanda: vi rispondiamo noi. Non procedete con '
                    .'l\'acquisto finché non vi abbiamo risposto.',
                'context' => [
                    'procurement_id' => $acquisto->id,
                    'asked_by' => $user->id,
                    'simulation' => $simulazione,
                ],
            ],
        );

        return back()->with(
            'success',
            'Abbiamo ricevuto la domanda e vi rispondiamo noi. Nel frattempo non procedete con l\'acquisto: '
            .'un acquisto diverso dal previsto può richiedere un\'autorizzazione.'
        );
    }

    private function pratica(?int $clientId, int $application): GrantApplication
    {
        abort_if($clientId === null, 403);

        return GrantApplication::query()
            ->where('client_id', $clientId)
            ->whereKey($application)
            ->with('client')
            ->firstOrFail();
    }

    /**
     * L'esito del simulatore in poche righe, per lo studio.
     *
     * @param  array<string, mixed>  $simulazione
     */
    private function sintesi(array $simulazione): string
    {
        if (($simulazione['ok'] ?? false) !== true) {
            return 'Simulazione non eseguita: '.($simulazione['message'] ?? 'motivo non indicato').'.';
        }

        $righe = ['Esito del simulatore (da valutare, non è una risposta):'];

        $richiesta = $simulazione['formal_request'] ?? null;

        if (is_array($richiesta)) {
            $righe[] = '- '.(($richiesta['required'] ?? false) ? 'serve una richiesta di variazione' : 'non risulta necessaria una richiesta formale')
                .(filled($richiesta['reason'] ?? null) ? ': '.$richiesta['reason'] : '');
        }

        $violazioni = count($simulazione['new_violations'] ?? []);
        $righe[] = $violazioni === 0
            ? '- nessuna nuova regola del bando violata'
            : sprintf('- %d regole del bando risulterebbero violate', $violazioni);

        if (($simulazione['exceeds_source'] ?? false) === true) {
            $righe[] = '- l\'importo supera quello della voce di piano';
        }

        return implode("\n", $righe);
    }
}
