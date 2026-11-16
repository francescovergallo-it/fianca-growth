<?php

namespace App\Http\Controllers;

use App\Enums\ClientAreaTextKind;
use App\Models\ClientAreaText;
use App\Models\ClientAreaTextAcceptance;
use App\Models\User;
use App\Services\ClientArea\ClientAreaTextService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Gestione dei testi dell'Area Cliente, lato amministratore.
 *
 * Guida, informativa privacy e testo del consenso AI si scrivono da qui. Non
 * stanno nel codice per due ragioni diverse: le spiegazioni della guida
 * cambiano dopo un mese di telefonate con i clienti, e l'informativa la
 * scrive il titolare del trattamento, non chi scrive il software.
 *
 * Il flusso è: **bozza → pubblica → (se cambia) versione nuova → pubblica**.
 * Una versione pubblicata non si modifica, perché l'accettazione registrata
 * deve continuare a puntare al testo che il cliente ha visto davvero.
 */
class ClientAreaTextController extends Controller
{
    public function __construct(private readonly ClientAreaTextService $texts) {}

    public function index(Request $request): Response
    {
        $this->authorize('manageSettings', User::class);

        $texts = ClientAreaText::query()
            ->orderBy('kind')
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->withCount([
                'acceptances as accepted_count' => fn ($query) => $query
                    ->where('decision', ClientAreaTextAcceptance::ACCEPTED),
                'acceptances as declined_count' => fn ($query) => $query
                    ->where('decision', ClientAreaTextAcceptance::DECLINED),
            ])
            ->get()
            ->map(fn (ClientAreaText $text): array => [
                'id' => $text->id,
                'kind' => $text->kind->value,
                'kind_label' => $text->kind->label(),
                'slug' => $text->slug,
                'version' => $text->version,
                'title' => $text->title,
                'excerpt' => mb_substr(trim($text->body), 0, 160),

                /*
                 * Il testo completo solo per le bozze.
                 *
                 * Sono le uniche modificabili, e sono poche. Mandare 100 KB
                 * per riga anche per le versioni pubblicate gonfierebbe
                 * l'elenco senza che nessuno possa usarli, dato che una
                 * versione pubblicata non si modifica.
                 */
                'body' => $text->isEditable() ? $text->body : null,
                'is_published' => $text->isPublished(),
                'published_at' => $text->published_at?->toDateString(),
                'is_editable' => $text->isEditable(),
                'requires_acceptance' => $text->requires_acceptance,
                'sort_order' => $text->sort_order,
                'accepted_count' => $text->accepted_count,
                'declined_count' => $text->declined_count,
            ])
            ->values()
            ->all();

        return Inertia::render('Settings/ClientAreaTexts/Index', [
            'texts' => $texts,
            'kinds' => ClientAreaTextKind::options(),

            /*
             * Lo stato dei due documenti che contano.
             *
             * Serve a rispondere a vista alla domanda «il gate dell'Area
             * Cliente è attivo?»: senza informativa pubblicata non lo è, e
             * non saperlo porterebbe a credere che i clienti l'abbiano
             * accettata.
             */
            'status' => [
                'privacy_published' => $this->texts
                    ->currentVersion(ClientAreaTextKind::Privacy) !== null,
                'ai_consent_published' => $this->texts
                    ->currentVersion(ClientAreaTextKind::ConsensoAi) !== null,
                'guide_sections' => $this->texts->publishedGuide()->count(),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('manageSettings', User::class);

        $validated = $request->validate([
            'kind' => ['required', Rule::enum(ClientAreaTextKind::class)],
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:100000'],
            'slug' => ['nullable', 'string', 'max:120'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $text = $this->texts->create($validated, $request->user());

        return back()->with('success', sprintf(
            'Bozza creata: %s, versione %s. Rileggila e pubblicala quando è pronta.',
            $text->title,
            $text->version
        ));
    }

    public function update(Request $request, ClientAreaText $clientAreaText): RedirectResponse
    {
        $this->authorize('manageSettings', User::class);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:100000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        try {
            $this->texts->update($clientAreaText, $validated, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Bozza aggiornata.');
    }

    public function publish(Request $request, ClientAreaText $clientAreaText): RedirectResponse
    {
        $this->authorize('manageSettings', User::class);

        try {
            $this->texts->publish($clientAreaText, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $message = $clientAreaText->kind === ClientAreaTextKind::Privacy
            ? 'Informativa pubblicata. Da ora i clienti devono prenderne atto al primo accesso.'
            : 'Testo pubblicato: i clienti lo vedono da subito.';

        return back()->with('success', $message);
    }

    public function unpublish(Request $request, ClientAreaText $clientAreaText): RedirectResponse
    {
        $this->authorize('manageSettings', User::class);

        $this->texts->unpublish($clientAreaText, $request->user());

        return back()->with(
            'success',
            'Testo ritirato. Le accettazioni già raccolte restano registrate: '
            .'riguardano un testo che è stato davvero mostrato.'
        );
    }

    /**
     * Crea una versione nuova a partire da una pubblicata.
     */
    public function newVersion(Request $request, ClientAreaText $clientAreaText): RedirectResponse
    {
        $this->authorize('manageSettings', User::class);

        $nuova = $this->texts->newVersionFrom($clientAreaText, $request->user());

        return back()->with('success', sprintf(
            'Creata la versione %s come bozza, copiando il testo della %s. '
            .'Modificala e pubblicala: la precedente resta a storico.',
            $nuova->version,
            $clientAreaText->version
        ));
    }

    /**
     * Elimina una bozza.
     *
     * Solo le bozze: una versione pubblicata è stata mostrata a qualcuno, e
     * cancellarla porterebbe via il testo a cui puntano le accettazioni.
     */
    public function destroy(Request $request, ClientAreaText $clientAreaText): RedirectResponse
    {
        $this->authorize('manageSettings', User::class);

        if ($clientAreaText->isPublished()) {
            return back()->with(
                'error',
                'Una versione pubblicata non si elimina: ritirala. '
                .'Le accettazioni dei clienti puntano a questo testo.'
            );
        }

        $clientAreaText->delete();

        return back()->with('success', 'Bozza eliminata.');
    }
}
