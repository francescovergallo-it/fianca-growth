<?php

namespace App\Providers;

use App\Listeners\RecordAuthenticationAudit;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Models\RadarItem;
use App\Models\User;
use App\Policies\ClientDocumentPolicy;
use App\Policies\ClientPolicy;
use App\Policies\GrantApplicationPolicy;
use App\Policies\GrantProgramPolicy;
use App\Policies\ProjectPolicy;
use App\Policies\RadarItemPolicy;
use App\Policies\UserPolicy;
use App\Services\Ateco\AtecoCatalogue;
use App\Services\Documents\Contracts\FileScanner;
use App\Services\Documents\DocumentValidity;
use App\Services\Documents\Scanners\NullFileScanner;
use App\Services\Hub\HubAiDelegation;
use App\Services\Invoices\Contracts\InvoiceSourceConnector;
use App\Services\Invoices\Sources\ManualUploadInvoiceSource;
use App\Services\Invoicing\Contracts\InvoicingGateway;
use App\Services\Invoicing\Gateways\NullInvoicingGateway;
use App\Services\Messaging\Contracts\InboundMailSource;
use App\Services\Messaging\Sources\NullInboundMailSource;
use App\Services\Settings\SettingsApplier;
use App\Services\Settings\SettingsManager;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Una sola istanza per richiesta: la cache interna delle impostazioni
        // evita di rileggere la tabella a ogni accesso.
        $this->app->singleton(SettingsManager::class);
        // Uno solo: ricorda i valori di partenza da rimettere al cambio di studio.
        $this->app->singleton(SettingsApplier::class);

        /*
         * Lo studio corrente: UNA istanza per richiesta, obbligatoriamente.
         *
         * Registrato come singleton perche' tiene stato: la risoluzione in
         * cache e il contesto forzato da `runAs()`. Con un binding normale
         * ogni `app(TenantContext::class)` restituirebbe un'istanza nuova, e
         * il `runAs()` impostato su una non sarebbe visto dal global scope che
         * interroga un'altra - cioe' le query dentro il blocco non sarebbero
         * vincolate allo studio richiesto, pur sembrando di esserlo.
         */
        $this->app->singleton(TenantContext::class);
        $this->app->scoped(DocumentValidity::class);
        // Dati fissi, uguali per tutti gli studi: si leggono una volta sola.
        $this->app->singleton(AtecoCatalogue::class);

        // La delega AI del lavoro in corso: tiene stato, come TenantContext.
        // Con un binding normale il fornitore AI dell'hub vedrebbe un'altra
        // istanza, senza la delega, e il lavoro fallirebbe come «senza
        // nessuno dietro».
        $this->app->singleton(HubAiDelegation::class);

        /*
         * Scansione antivirus dei file caricati dai clienti.
         *
         * L'implementazione predefinita non scansiona: registra una riga di
         * log e restituisce "non eseguita", che e' diverso da "pulito".
         * Attivare ClamAV in futuro significa registrare qui un'altra
         * implementazione di FileScanner, senza toccare il flusso di
         * caricamento.
         */
        $this->app->bind(FileScanner::class, NullFileScanner::class);

        /*
         * Sorgente delle fatture passive (§3.11).
         *
         * Oggi l'unica implementazione e' il caricamento manuale. Il giorno in
         * cui si collega il gestionale del cliente, un intermediario o il
         * cassetto fiscale, si registra qui un'altra implementazione e il
         * resto della piattaforma non cambia: ExpenseService non sa da dove
         * arrivano le fatture, e non deve saperlo.
         */
        $this->app->bind(InvoiceSourceConnector::class, ManualUploadInvoiceSource::class);

        /*
         * Chi emette le fatture: FIANCA Hub, non questa piattaforma.
         *
         * L'hub ha gia' il suo sistema fino all'emissione. Qui si decide
         * soltanto cosa va fatturato - il mandato, le condizioni congelate,
         * l'importo maturato - e si consegna.
         *
         * L'implementazione predefinita non consegna niente e lo DICHIARA:
         * l'interfaccia puo' cosi' dire che la fatturazione non e' collegata,
         * invece di far credere che le fatture partano da sole. Il giorno in
         * cui l'hub espone la sua interfaccia si registra qui un'altra
         * implementazione e il resto del codice non cambia.
         */
        $this->app->bind(InvoicingGateway::class, NullInvoicingGateway::class);

        /*
         * Posta in arrivo: nessuna sorgente collegata.
         *
         * Come sopra, e per lo stesso motivo. Qui manca però una DECISIONE
         * prima dell'implementazione: casella IMAP che la piattaforma legge,
         * oppure indirizzo della piattaforma a cui si inoltra. Sono due
         * architetture diverse, e scriverne una prima della risposta sarebbe
         * stato lavoro buttato per metà.
         */
        $this->app->bind(InboundMailSource::class, NullInboundMailSource::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        // Le impostazioni salvate dall'admin sovrascrivono la configurazione
        // prima che parta la richiesta: da qui in poi tutto il codice legge
        // config() e ottiene i valori scelti dal pannello.
        $this->app->booted(function (): void {
            $this->app->make(SettingsApplier::class)->apply();
        });

        $this->registerTenantListeners();
        $this->registerAuditListeners();
        $this->configureProxiesAndHttps();

        Gate::policy(Client::class, ClientPolicy::class);
        Gate::policy(ClientDocument::class, ClientDocumentPolicy::class);
        Gate::policy(GrantProgram::class, GrantProgramPolicy::class);
        Gate::policy(RadarItem::class, RadarItemPolicy::class);
        Gate::policy(GrantApplication::class, GrantApplicationPolicy::class);
        Gate::policy(Project::class, ProjectPolicy::class);
        Gate::policy(User::class, UserPolicy::class);

        /*
         * Superadmin e admin di studio possono tutto. Tutto il resto passa
         * dalle policy, che negano per default: una abilità non prevista è
         * vietata, non permessa.
         *
         * Il supervisore NON passa da qui: vede tutto il portafoglio (lo dice
         * `visibleClientIds()`) ma le abilità gliele concedono le policy una
         * per una. Metterlo qui gli darebbe anche la gestione utenti, che non
         * è il suo ruolo, e gliela darebbe in silenzio.
         */
        Gate::define('signature.use', fn (User $user): bool => $user->isStaff()
            && (bool) $user->can_use_client_signatures
            && (bool) config('fianca.signature_module_enabled'));

        Gate::before(function (User $user, string $ability, array $arguments = []): ?bool {
            /*
             * L'uso di timbro e firma del cliente non passa da qui.
             *
             * Il parere legale chiede un permesso DEDICATO: nemmeno l'admin lo
             * ha per il solo fatto di essere admin. Può darselo, ma è un atto
             * esplicito e registrato, non un effetto collaterale del ruolo.
             */
            if ($ability === 'signature.use') {
                return null;
            }

            // «Valida bandi» è un permesso dato a una persona: decide la policy.
            if ($ability === 'validate' && ($arguments[0] ?? null) instanceof GrantProgram) {
                return null;
            }

            if (! $user->canAdminister()) {
                return null;
            }

            /*
             * Un admin di studio non mette le mani su un superadmin.
             *
             * Senza questa riga l'isolamento fra studi avrebbe una porta sul
             * retro: l'admin non può *assegnarsi* il ruolo superadmin (lo
             * impedisce la convalida), ma potrebbe modificare l'utente
             * superadmin esistente — cambiargli l'email, reimpostargli la
             * password — ed entrare da lì. Qui si esce da Gate::before e
             * decide UserPolicy, che nega.
             */
            $subject = $arguments[0] ?? null;

            if (! $user->isSuperadmin() && $subject instanceof User && $subject->isSuperadmin()) {
                return null;
            }

            return true;
        });
    }

    /**
     * Lo studio corrente si ricalcola quando cambia chi sta guardando.
     *
     * `TenantContext` mette in cache anche la risposta «nessun utente», che
     * arriva prima che la richiesta risolva l'autenticazione: senza questo
     * azzeramento, quella risposta resterebbe valida per tutta la richiesta e
     * il filtro per studio non si applicherebbe mai. Con esso la cache resta,
     * e si invalida nel momento esatto in cui un utente viene risolto.
     *
     * `Authenticated` e non solo `Login`: `Login` scatta all'accesso, mentre
     * nelle richieste successive l'utente arriva dalla sessione ed e'
     * `Authenticated` l'unico evento che si vede.
     */
    private function registerTenantListeners(): void
    {
        $azzera = function (): void {
            $this->app->make(TenantContext::class)->forgetResolvedUser();
        };

        Event::listen(Authenticated::class, $azzera);
        Event::listen(Login::class, $azzera);
        Event::listen(Logout::class, $azzera);
    }

    /**
     * Accessi, uscite, tentativi falliti e reimpostazioni password finiscono
     * in audit_logs attraverso gli eventi di Laravel: i controller di
     * autenticazione restano intatti.
     */
    private function registerAuditListeners(): void
    {
        Event::listen(Login::class, [RecordAuthenticationAudit::class, 'handleLogin']);
        Event::listen(Logout::class, [RecordAuthenticationAudit::class, 'handleLogout']);
        Event::listen(Failed::class, [RecordAuthenticationAudit::class, 'handleFailed']);
        Event::listen(Lockout::class, [RecordAuthenticationAudit::class, 'handleLockout']);
        Event::listen(PasswordReset::class, [RecordAuthenticationAudit::class, 'handlePasswordReset']);
    }

    /**
     * Proxy fidati e HTTPS forzato.
     *
     * Qui e non in `bootstrap/app.php`: dentro `withMiddleware()` la
     * configurazione non e' ancora caricata, e leggere `env()` a quel punto
     * sembrerebbe funzionare per poi restituire null con la config in cache,
     * cioe' esattamente in produzione.
     */
    private function configureProxiesAndHttps(): void
    {
        /*
         * Proxy di cui fidarsi per X-Forwarded-*.
         *
         * Vuoto = nessuno, ed e' il default sicuro. Dietro un reverse proxy
         * va impostato, altrimenti Laravel vede l'IP del proxy come IP del
         * client e il rate limit per IP diventa un rate limit globale.
         *
         * In produzione si indica l'IP del proxy, non `*`: `*` significa
         * fidarsi di chiunque dichiari un X-Forwarded-For, cioe' permettere a
         * chiunque di falsificare il proprio IP.
         */
        $proxies = config('security.trusted_proxies');

        if (filled($proxies)) {
            TrustProxies::at(
                $proxies === '*' ? '*' : array_map('trim', explode(',', (string) $proxies))
            );
        }

        /*
         * HTTPS negli URL generati.
         *
         * Senza, dietro un proxy che termina il TLS i link assoluti nelle
         * email escono in http, e un cliente che clicca viene reindirizzato
         * perdendo la sessione.
         *
         * Il default segue APP_URL; `security.force_https` lo forza, perche'
         * in staging APP_URL puo' essere diverso da quello che vede il
         * browser.
         */
        $force = config('security.force_https');

        if ($force === null) {
            $force = str_starts_with((string) config('app.url'), 'https://');
        }

        if (filter_var($force, FILTER_VALIDATE_BOOLEAN)) {
            URL::forceScheme('https');
        }
    }
}
