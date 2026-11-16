<?php

namespace App\Providers;

use App\Listeners\RecordAuthenticationAudit;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Models\User;
use App\Policies\ClientDocumentPolicy;
use App\Policies\ClientPolicy;
use App\Policies\GrantApplicationPolicy;
use App\Policies\GrantProgramPolicy;
use App\Policies\ProjectPolicy;
use App\Policies\UserPolicy;
use App\Services\Documents\Contracts\FileScanner;
use App\Services\Documents\Scanners\NullFileScanner;
use App\Services\Invoices\Contracts\InvoiceSourceConnector;
use App\Services\Invoices\Sources\ManualUploadInvoiceSource;
use App\Services\Settings\SettingsApplier;
use App\Services\Settings\SettingsManager;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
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

        $this->registerAuditListeners();

        Gate::policy(Client::class, ClientPolicy::class);
        Gate::policy(ClientDocument::class, ClientDocumentPolicy::class);
        Gate::policy(GrantProgram::class, GrantProgramPolicy::class);
        Gate::policy(GrantApplication::class, GrantApplicationPolicy::class);
        Gate::policy(Project::class, ProjectPolicy::class);
        Gate::policy(User::class, UserPolicy::class);

        // L'admin può tutto. Tutto il resto passa dalle policy, che negano
        // per default: una abilità non prevista è vietata, non permessa.
        Gate::before(function (User $user, string $ability): ?bool {
            return $user->isAdmin() ? true : null;
        });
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
}
