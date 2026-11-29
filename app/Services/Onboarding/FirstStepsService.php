<?php

namespace App\Services\Onboarding;

use App\Enums\ClientAreaTextKind;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\Ai\AiGateway;
use App\Services\Ai\Providers\HubAiProvider;
use App\Services\ClientArea\ClientAreaTextService;
use App\Services\Hub\HubClient;
use App\Services\Settings\SettingsManager;
use Throwable;

/**
 * I primi passi di uno studio sulla piattaforma, nell'ordine in cui servono.
 *
 * Nati il 29/11/2026 da una domanda semplice: «non si capisce da dove
 * partire». Ogni passo si spunta da solo guardando lo stato vero della
 * piattaforma, non una casella da segnare a mano: una lista che dice
 * «fatto» per una cosa non fatta si impara a ignorare.
 *
 * L'ordine è quello delle dipendenze: un cliente non si invita prima che
 * esista l'azienda, una pratica non si apre senza un bando nel catalogo.
 */
class FirstStepsService
{
    public function __construct(
        private readonly SettingsManager $settings,
        private readonly ClientAreaTextService $texts,
        private readonly AiGateway $ai,
    ) {}

    /**
     * @return array<int, array{key: string, label: string, hint: string, done: bool, action: string, route: string}>
     */
    public function steps(): array
    {
        return [
            [
                'key' => 'studio',
                'label' => 'Completa i dati dello studio',
                'hint' => 'Ragione sociale e partita IVA: finiscono sulla carta intestata di ogni documento.',
                'done' => $this->settings->isConfigured('studio.name') && $this->settings->isConfigured('studio.vat_number'),
                'action' => 'Apri le configurazioni',
                'route' => route('settings.index'),
            ],
            [
                'key' => 'email',
                'label' => 'Collega la posta in uscita',
                'hint' => 'Senza, inviti, promemoria e richieste di documenti non partono: restano nel registro.',
                'done' => $this->mailReady(),
                'action' => 'Configura la posta',
                'route' => route('settings.index'),
            ],
            [
                'key' => 'ai',
                'label' => config('fianca.hub.accesso') ? 'Fai attivare l\'AI dal cruscotto FIANCA' : 'Collega il modello AI',
                'hint' => config('fianca.hub.accesso')
                    ? 'L\'AI passa da FIANCA: la accende lo staff FIANCA e la concede alla tua azienda. Serve per leggere i documenti, le schede del radar e le proposte di intervento.'
                    : 'Serve per leggere i documenti, le schede del radar e le proposte di intervento. Il resto funziona anche senza.',
                'done' => $this->aiReady(),
                'action' => config('fianca.hub.accesso') ? 'Apri il cruscotto FIANCA' : 'Inserisci la chiave',
                'route' => config('fianca.hub.accesso') ? HubClient::pagina('cruscotto') : route('settings.index'),
            ],
            [
                'key' => 'privacy',
                'label' => 'Pubblica l\'informativa per i clienti',
                'hint' => 'Il cliente la accetta al primo accesso alla sua area: senza, entra senza averla vista.',
                'done' => $this->texts->currentVersion(ClientAreaTextKind::Privacy) !== null,
                'action' => 'Scrivi l\'informativa',
                'route' => route('settings.client-area-texts.index'),
            ],
            [
                'key' => 'client',
                'label' => 'Inserisci il primo cliente',
                'hint' => 'L\'azienda: da lì partono progetti, pratiche, documenti e opportunità.',
                'done' => Client::query()->exists(),
                'action' => 'Nuovo cliente',
                'route' => route('clients.create'),
            ],
            [
                'key' => 'invite',
                'label' => 'Invita il cliente nella sua area',
                'hint' => 'Riceve un link per entrare: vede cosa gli serve fare, carica i documenti, segue le pratiche.',
                'done' => User::query()->where('role', UserRole::Client->value)->exists()
                    || UserInvitation::query()->whereNull('revoked_at')->where('role', UserRole::Client->value)->exists(),
                // Con l'identità dall'hub le persone si invitano dal
                // cruscotto FIANCA, come in Contract.
                'action' => config('fianca.hub.accesso') ? 'Invita dal cruscotto FIANCA' : 'Invita dalla scheda cliente',
                'route' => config('fianca.hub.accesso') ? HubClient::pagina('cruscotto/persone') : route('clients.index'),
            ],
            [
                'key' => 'catalogue',
                'label' => 'Metti in catalogo almeno un bando attivo',
                'hint' => 'A mano, o portandolo dal radar: senza bandi attivi non si apre una pratica e il matcher non propone niente.',
                'done' => GrantProgram::query()->where('is_active', true)->exists(),
                'action' => 'Guarda il radar',
                'route' => route('radar.index'),
            ],
            [
                'key' => 'work',
                'label' => 'Apri la prima pratica o il primo progetto',
                'hint' => 'Una pratica di finanza agevolata, o un progetto del Metodo 4A per lo stesso cliente.',
                'done' => GrantApplication::query()->exists() || Project::query()->exists(),
                'action' => 'Nuova pratica',
                'route' => route('grant-applications.create'),
            ],
        ];
    }

    private function mailReady(): bool
    {
        $mailer = (string) ($this->settings->get('mail.mailer') ?? config('mail.default'));

        // «log» e «array» scrivono le email da qualche parte, ma non le mandano.
        return ! in_array($mailer, ['log', 'array', ''], true)
            && ($mailer !== 'smtp' || $this->settings->isConfigured('mail.host'));
    }

    private function aiReady(): bool
    {
        try {
            $fornitore = $this->ai->resolveProvider();

            // Con l'hub «configurato» vuol dire solo che c'è la chiave del
            // modulo: se l'AI c'è davvero per questa azienda lo dice l'hub.
            if ($fornitore instanceof HubAiProvider) {
                return $fornitore->stato()['attiva'];
            }

            return $fornitore->isConfigured();
        } catch (Throwable) {
            return false;
        }
    }
}
