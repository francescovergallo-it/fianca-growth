<?php

namespace App\Http\Middleware;

use App\Models\Alert;
use App\Models\Client;
use App\Models\User;
use App\Services\Hub\HubClient;
use App\Services\Notifications\ClientNotifier;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            /*
             * L'identità dall'hub FIANCA: se è accesa, le persone, la
             * password e il secondo fattore si gestiscono sul cruscotto FIANCA
             * (come in Contract), e le pagine mandano lì.
             */
            'hubAccesso' => config('fianca.hub.accesso') ? [
                'persone' => HubClient::pagina('cruscotto/persone'),
                'password_dimenticata' => HubClient::pagina('password/dimenticata'),
                'sicurezza' => HubClient::pagina('cruscotto/sicurezza'),
            ] : null,
            'auth' => [
                // Allowlist esplicita: il modello User intero esporrebbe al
                // frontend anche google_workspace_token e i preset interni.
                'user' => $user === null ? null : [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role?->value,
                    'role_label' => $user->role?->label(),
                    'client_id' => $user->client_id,
                    'client_sub_role' => $user->client_sub_role?->value,
                    'must_change_password' => (bool) $user->must_change_password,
                    'email_digest_enabled' => (bool) $user->email_digest_enabled,
                    'google_workspace_connected' => filled($user->google_workspace_id),
                ],
                // Permessi grossolani per nascondere i comandi nell'interfaccia.
                // Il controllo vincolante resta lato server (policy e middleware).
                'can' => [
                    'manage' => (bool) $user?->canWrite(),
                    'administer' => (bool) $user?->canAdminister(),

                    /*
                     * Chi vede l'intero portafoglio: supervisione e
                     * contabilita'. Distinto da `administer` perche' il
                     * supervisore non gestisce utenti ne' configurazioni, ma
                     * vede il carico di tutti e conferma gli incassi.
                     */
                    'supervise' => (bool) ($user?->role?->seesFullPortfolio() ?? false),
                    'is_viewer' => (bool) $user?->isViewer(),
                    'is_client' => (bool) $user?->isClientUser(),
                    'export_bulk' => (bool) $user?->canWrite(),
                    // La pagina «Deleghe, timbri e firme» esiste solo a modulo acceso.
                    'signatures_module' => (bool) config('fianca.signature_module_enabled') && (bool) $user?->isStaff(),
                ],
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),

                /*
                 * `warning`: riuscito, ma con qualcosa da controllare.
                 *
                 * Serve dove l'operazione e' andata a buon fine e il
                 * risultato va comunque verificato - una fattura letta da un
                 * PDF con l'AI. Colorare di verde un messaggio del genere
                 * insegna a non leggerlo; colorarlo di rosso farebbe credere
                 * che l'operazione sia falcircuita.
                 */
                'warning' => fn () => $request->session()->get('warning'),

                // Bandi del catalogo che sembrano quello che si sta creando.
                'duplicates' => fn () => $request->session()->get('duplicates'),

                // L'anteprima di una modifica ai documenti che tocca pratiche aperte.
                'document_changes' => fn () => $request->session()->get('document_changes'),

                /*
                 * Il dettaglio di cio' che un import ha lasciato fuori.
                 *
                 * Un elenco e non un numero: «28 su 31 importate» lascia a chi
                 * legge il compito di scoprire quali tre mancano, e su un piano
                 * di spesa sono decine di migliaia di euro che non tornano.
                 */
                'import_skipped' => fn () => $request->session()->get('import_skipped'),
            ],
            /*
             * Notifiche non lette, per la campanella dell'Area Cliente.
             *
             * In una closure: così la query non parte sulle visite parziali
             * che non la chiedono, e non parte affatto per gli operatori —
             * `unreadCountFor()` restituisce 0 senza interrogare il database
             * quando l'utente non è un utente cliente.
             */
            'unreadNotifications' => fn (): int => $user === null
                ? 0
                : app(ClientNotifier::class)->unreadCountFor($user),
            /*
             * Gli avvisi assegnati a me e ancora aperti, per il numero
             * accanto alla voce «Avvisi». In una closure, e zero per i clienti
             * (che non hanno gli Avvisi): la query non parte dove non serve.
             */
            'myOpenAlerts' => fn (): int => $user === null || $user->isClientUser()
                ? 0
                : Alert::query()->where('assigned_to', $user->id)->open()->count(),
            // Le aziende fra cui scegliere. Vuoto per chi ne segue una sola:
            // il selettore non compare.
            'companies' => fn (): array => $this->companies($user),
            /*
             * L'assistente dell'Area Cliente è attivo?
             *
             * Serve al layout del cliente per mostrare o no la voce di menu.
             * Spento, la voce non compare: una voce che porta a una pagina che
             * dice «non attivo» si prova una volta e poi resta lì a ricordare
             * che qualcosa manca.
             */
            'clientAssistantEnabled' => $user !== null
                && $user->isClientUser()
                && (bool) config('fianca.client_assistant.enabled', false),

            // Il prodotto con cui la piattaforma si presenta.
            'product' => [
                'name' => (string) config('fianca.product.name', 'FIANCA Growth'),
                'tagline' => (string) config('fianca.product.tagline', ''),
                'suite' => (string) config('fianca.product.suite', ''),
                'version' => (string) config('fianca.product.version', ''),
            ],
            'partner' => [
                'name' => (string) config('fianca.partner.name', ''),
                'logo' => (string) config('fianca.partner.logo', ''),
            ],
            // Chi sviluppa il software: soggetto distinto dallo studio che
            // eroga il servizio. I campi vuoti non vengono mostrati. Sono i
            // dati del piede della collana FIANCA (FiancaFooter.vue).
            'softwareOwner' => [
                'name' => (string) config('fianca.software_owner.name', ''),
                'holder' => (string) config('fianca.software_owner.holder', ''),
                'address' => (string) config('fianca.software_owner.address', ''),
                'city' => (string) config('fianca.software_owner.city', ''),
                'vat_number' => (string) config('fianca.software_owner.vat_number', ''),
                'email' => (string) config('fianca.software_owner.email', ''),
                'website_url' => (string) config('fianca.software_owner.website_url', ''),
            ],
            // Lo studio che eroga il servizio al cliente finale.
            'ownerCompany' => [
                'display_name' => (string) config('owner_company.display_name', ''),
                'address' => (string) config('owner_company.address', ''),
                'city' => (string) config('owner_company.city', ''),
                'province' => (string) config('owner_company.province', ''),
                'vat_number' => (string) config('owner_company.vat_number', ''),
                'rea_number' => (string) config('owner_company.rea_number', ''),
                'pec' => (string) config('owner_company.pec', ''),
                'email' => (string) config('owner_company.email', ''),
                'sdi_code' => (string) config('owner_company.sdi_code', ''),
                'website_url' => (string) config('owner_company.website_url', ''),
                'personal_website_url' => (string) config('owner_company.personal_website_url', ''),
            ],
        ];
    }

    /**
     * @return array<int, array{id: int, name: string, unread: int}>
     */
    private function companies(?User $user): array
    {
        if ($user === null || ! $user->isClientUser()) {
            return [];
        }

        $companies = $user->companies()->get(['clients.id', 'company_name']);

        if ($companies->count() < 2) {
            return [];
        }

        $unread = app(ClientNotifier::class)->unreadCountsByCompany($user);

        return $companies
            ->map(fn (Client $client): array => [
                'id' => $client->id,
                'name' => $client->company_name,
                'unread' => $unread[$client->id] ?? 0,
            ])
            ->values()
            ->all();
    }
}
