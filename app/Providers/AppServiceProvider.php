<?php

namespace App\Providers;

use App\Models\Client;
use App\Models\Project;
use App\Models\User;
use App\Policies\ClientPolicy;
use App\Policies\ProjectPolicy;
use App\Policies\UserPolicy;
use App\Services\Settings\SettingsApplier;
use App\Services\Settings\SettingsManager;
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

        Gate::policy(Client::class, ClientPolicy::class);
        Gate::policy(Project::class, ProjectPolicy::class);
        Gate::policy(User::class, UserPolicy::class);

        // L'admin può tutto. Tutto il resto passa dalle policy, che negano
        // per default: una abilità non prevista è vietata, non permessa.
        Gate::before(function (User $user, string $ability): ?bool {
            return $user->isAdmin() ? true : null;
        });
    }
}
