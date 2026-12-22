<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\ClientParticipation;
use App\Models\ClientPerson;
use App\Rules\FourDigitYear;
use App\Services\Grants\CompanyStructureService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Soggetti e partecipazioni di un'azienda.
 *
 * Controller sottile: convalida, autorizza, delega a
 * `CompanyStructureService`. Nessuna regola di aggregazione qui dentro —
 * nessuna da nessuna parte, finché le soglie non sono validate.
 */
class ClientStructureController extends Controller
{
    public function __construct(private readonly CompanyStructureService $structure) {}

    // ------------------------------------------------------------------
    // Persone
    // ------------------------------------------------------------------

    public function storePerson(Request $request, Client $client): RedirectResponse
    {
        Gate::authorize('update', $client);

        $validated = $this->validatePerson($request, $client);

        $this->structure->storePerson($client, $validated, $request->user());

        return back()->with('success', 'Soggetto aggiunto.');
    }

    public function updatePerson(Request $request, Client $client, ClientPerson $person): RedirectResponse
    {
        Gate::authorize('update', $client);

        $validated = $this->validatePerson($request, $client);

        $this->structure->updatePerson($person, $validated, $request->user());

        return back()->with('success', 'Soggetto aggiornato.');
    }

    public function destroyPerson(Client $client, ClientPerson $person): RedirectResponse
    {
        Gate::authorize('update', $client);

        $person->delete();

        return back()->with('success', 'Soggetto rimosso.');
    }

    /**
     * La virgola decimale arriva prima della convalida.
     *
     * Chi legge una visura scrive «51,5», non «51.5»: per PHP quella stringa
     * non e' un numero, e la regola `numeric` la rifiuterebbe con «deve essere
     * un numero» davanti a un numero scritto come si scrive in italiano.
     */
    private function normalizePercent(Request $request): void
    {
        /*
         * Anche i diritti di voto, non solo le quote.
         *
         * Si scrive «51,5%» come si scrive in italiano: senza la
         * normalizzazione la validazione `numeric` rifiuta la virgola, e il
         * messaggio parla di un numero non valido su un numero scritto bene.
         */
        foreach (['ownership_percent', 'voting_percent'] as $campo) {
            $valore = $request->input($campo);

            if (is_string($valore) && $valore !== '') {
                $request->merge([
                    $campo => str_replace([' ', '%', ','], ['', '', '.'], $valore),
                ]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePerson(Request $request, Client $client): array
    {
        $this->normalizePercent($request);

        return $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'fiscal_code' => ['nullable', 'string', 'max:16'],
            'birth_date' => ['nullable', 'date', new FourDigitYear],
            'birth_place' => ['nullable', 'string', 'max:255'],
            'is_legal_representative' => ['nullable', 'boolean'],
            'is_administrator' => ['nullable', 'boolean'],
            'is_shareholder' => ['nullable', 'boolean'],
            'role_title' => ['nullable', 'string', 'max:255'],
            'appointed_at' => ['nullable', 'date', new FourDigitYear],
            'ownership_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'identity_document_type' => [
                'nullable',
                Rule::in(array_keys(ClientPerson::DOCUMENT_TYPES)),
            ],
            'identity_document_number' => ['nullable', 'string', 'max:64'],
            'identity_document_expires_at' => ['nullable', 'date', new FourDigitYear],

            /*
             * Il documento in archivio deve essere DI QUESTA azienda.
             *
             * Senza il vincolo sul client_id, un id qualunque collegherebbe il
             * documento di un'altra impresa: non si vedrebbe niente di strano
             * in pagina, e il file aperto dal link sarebbe quello sbagliato.
             */
            'identity_document_id' => [
                'nullable',
                Rule::exists('client_documents', 'id')->where('client_id', $client->id),
            ],
            'source_document_id' => [
                'nullable',
                Rule::exists('client_documents', 'id')->where('client_id', $client->id),
            ],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'source' => ['nullable', 'string', 'max:24'],
        ], [], [
            'full_name' => 'nome e cognome',
            'ownership_percent' => 'quota',
            'identity_document_expires_at' => 'scadenza del documento',
        ]);
    }

    // ------------------------------------------------------------------
    // Partecipazioni
    // ------------------------------------------------------------------

    public function storeParticipation(Request $request, Client $client): RedirectResponse
    {
        Gate::authorize('update', $client);

        $this->normalizePercent($request);

        $validated = $request->validate([
            'participated_name' => ['required', 'string', 'max:255'],
            'participated_vat_number' => ['nullable', 'string', 'max:32'],

            /*
             * L'azienda partecipata, se è già in anagrafica.
             *
             * `exists` senza altro vincolo: il filtro per studio lo applica
             * già il global scope sulla tabella, quindi un id di un altro
             * studio non esisterebbe comunque per questa richiesta.
             */
            'participated_client_id' => ['nullable', 'integer', 'exists:clients,id'],

            /*
             * Il verso della partecipazione.
             *
             * `in` = l'altra impresa possiede il nostro cliente, ed è il caso
             * che prima non si poteva registrare: senza, un cliente
             * controllato da una grande impresa risultava autonomo, restava
             * micro e la domanda cadeva in istruttoria.
             */
            'direction' => [
                'nullable',
                Rule::in([ClientParticipation::DIRECTION_OUT, ClientParticipation::DIRECTION_IN]),
            ],

            'ownership_percent' => ['required', 'numeric', 'min:0', 'max:100'],

            // I diritti di voto, quando differiscono dalle quote: conta la
            // percentuale più alta fra i due.
            'voting_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],

            'relation_type' => [
                'nullable',
                Rule::in(array_keys(ClientParticipation::RELATION_TYPES)),
            ],
            'has_control' => ['nullable', 'boolean'],

            // Dal 25% in mano a enti pubblici l'impresa non è PMI, fuori da
            // qualunque formula sulle soglie.
            'is_public_entity' => ['nullable', 'boolean'],

            'investor_exception' => [
                'nullable',
                Rule::in(array_keys(ClientParticipation::INVESTOR_EXCEPTIONS)),
            ],
            'source' => ['nullable', 'string', 'max:24'],
            'source_document_id' => [
                'nullable',
                Rule::exists('client_documents', 'id')->where('client_id', $client->id),
            ],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [], [
            'participated_name' => 'denominazione della partecipata',
            'ownership_percent' => 'quota',
        ]);

        // La partecipata collegata deve essere un cliente visibile a chi
        // agisce: `exists` da solo permetterebbe di collegare — e di leggere i
        // bilanci aggregati e il de minimis di — un'azienda non assegnata. Se
        // non è visibile si conserva la sola denominazione libera.
        if (filled($validated['participated_client_id'] ?? null)
            && Client::query()->visibleTo($request->user())->whereKey($validated['participated_client_id'])->doesntExist()) {
            $validated['participated_client_id'] = null;
        }

        try {
            $this->structure->storeParticipation($client, $validated, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Partecipazione registrata.');
    }

    public function destroyParticipation(Client $client, ClientParticipation $participation): RedirectResponse
    {
        Gate::authorize('update', $client);

        $participation->delete();

        return back()->with('success', 'Partecipazione rimossa.');
    }
}
