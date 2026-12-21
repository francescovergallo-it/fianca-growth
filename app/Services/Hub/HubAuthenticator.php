<?php

namespace App\Services\Hub;

use App\Console\Commands\HubSyncRegistry;
use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * L'accesso dall'hub FIANCA, nell'ordine del contratto (§5):
 *
 *     login → (totp) → io → verifica
 *
 * L'hub dice chi è la persona, per quale azienda lavora e se può entrare;
 * Growth decide cosa sa fare (il ruolo) e cosa vede (lo studio). La riga
 * locale si ritrova con `hub_utente_id`, mai con l'email: chi cambia
 * indirizzo sull'hub deve ritrovare le sue pratiche.
 *
 * Unica eccezione all'email: l'**aggancio** di un utente che esisteva prima
 * dell'hub (nessun `hub_utente_id` ancora). Succede una volta per persona,
 * al primo accesso dall'hub, e da lì la chiave è l'id.
 */
class HubAuthenticator
{
    public function __construct(
        private HubClient $hub,
        private HubSession $sessione,
        private AuditLogger $audit,
    ) {}

    public function login(string $email, string $password): HubLoginResult
    {
        try {
            $risposta = $this->hub->login($email, $password);
        } catch (HubUnavailable $e) {
            return $this->irraggiungibile($e);
        }

        $corpo = $this->corpo($risposta);

        if ($risposta->status() === 401) {
            return HubLoginResult::di(HubLoginResult::CREDENZIALI);
        }

        if ($risposta->status() === 403) {
            return ($corpo['esito'] ?? null) === 'totp_da_attivare'
                ? HubLoginResult::di(HubLoginResult::TOTP_DA_ATTIVARE, [
                    'attiva_su' => $corpo['attiva_su'] ?? HubClient::pagina('cruscotto/sicurezza'),
                ])
                : HubLoginResult::di(HubLoginResult::DISATTIVATO);
        }

        if ($risposta->successful()) {
            // Prima `serve`, poi il gettone: è il controllo che il contratto
            // chiede di fare in quest'ordine.
            if (isset($corpo['serve'])) {
                return HubLoginResult::di(HubLoginResult::SERVE_TOTP, [
                    'sfida' => (string) ($corpo['sfida'] ?? ''),
                    'scade_fra_secondi' => (int) ($corpo['scade_fra_secondi'] ?? 300),
                ]);
            }

            if (filled($corpo['access_token'] ?? null)) {
                return $this->completa($corpo);
            }
        }

        return $this->inattesa('login', $risposta);
    }

    public function totp(string $sfida, string $codice): HubLoginResult
    {
        try {
            $risposta = $this->hub->totp($sfida, $codice);
        } catch (HubUnavailable $e) {
            return $this->irraggiungibile($e);
        }

        $corpo = $this->corpo($risposta);
        $esito = $corpo['esito'] ?? null;

        if ($risposta->successful() && filled($corpo['access_token'] ?? null)) {
            return $this->completa($corpo);
        }

        if ($risposta->status() === 429) {
            return HubLoginResult::di(HubLoginResult::TENTATIVI_FINITI);
        }

        return match ($esito) {
            'codice_errato' => HubLoginResult::di(HubLoginResult::CODICE_ERRATO, [
                'tentativi_rimasti' => $corpo['tentativi_rimasti'] ?? null,
            ]),
            'sfida_scaduta' => HubLoginResult::di(HubLoginResult::SFIDA_SCADUTA),
            'sfida_sconosciuta' => HubLoginResult::di(HubLoginResult::SFIDA_SCONOSCIUTA),
            'tentativi_finiti' => HubLoginResult::di(HubLoginResult::TENTATIVI_FINITI),
            default => $this->inattesa('totp', $risposta),
        };
    }

    /**
     * Ripassa dall'hub per chi è già dentro: ogni cinque minuti, e subito
     * dopo un gettone scaduto. Restituisce false quando la sessione non vale
     * più (persona spenta, password cambiata, licenza decaduta, accesso
     * tolto): chi chiama la chiude e rimanda al login.
     */
    public function riverifica(User $user): bool
    {
        $token = $this->sessione->token();

        if ($token === null) {
            return false;
        }

        try {
            if ($this->sessione->scaduto() && ! $this->rinnova()) {
                return false;
            }

            $risposta = $this->hub->verifica((string) $this->sessione->token());

            // Un 401 può essere solo il gettone scaduto prima del previsto:
            // si rinnova una volta, poi si arrende.
            if ($risposta->status() === 401 && $this->rinnova()) {
                $risposta = $this->hub->verifica((string) $this->sessione->token());
            }
        } catch (HubUnavailable $e) {
            // Hub fermo: si lascia lavorare chi è già dentro e si riprova al
            // giro dopo. Chiudere fuori tutti perché l'hub è giù farebbe di
            // un guasto dell'hub un guasto di tutti i moduli.
            Log::warning('Hub non raggiungibile in riverifica', ['user_id' => $user->id, 'errore' => $e->getMessage()]);

            return true;
        }

        if (! $risposta->successful()) {
            return false;
        }

        $verifica = $this->corpo($risposta);

        if (! ($verifica['autorizzato'] ?? false) || ! ($verifica['abilitato'] ?? false)) {
            return false;
        }

        $this->allineaRuolo($user, $verifica, staff: $user->isSuperadmin());
        $this->sessione->segnaVerificato();

        return true;
    }

    public function esci(): void
    {
        $token = $this->sessione->token();
        $this->sessione->dimentica();

        if ($token === null) {
            return;
        }

        try {
            $this->hub->logout($token);
        } catch (HubUnavailable) {
            // L'uscita locale è già fatta; il gettone scade da solo.
        }
    }

    private function rinnova(): bool
    {
        $refresh = $this->sessione->refreshToken();

        if ($refresh === null) {
            return false;
        }

        $risposta = $this->hub->refresh($refresh);
        $corpo = $this->corpo($risposta);

        if (! $risposta->successful() || blank($corpo['access_token'] ?? null)) {
            return false;
        }

        $this->sessione->rinnova($corpo);

        return true;
    }

    /**
     * Dopo i gettoni: chi è (io), se può lavorare qui (verifica), e la riga
     * locale.
     *
     * @param  array<string, mixed>  $gettoni
     */
    private function completa(array $gettoni): HubLoginResult
    {
        $token = (string) $gettoni['access_token'];

        try {
            $rispostaIo = $this->hub->io($token);
            if (! $rispostaIo->successful()) {
                return $this->inattesa('io', $rispostaIo);
            }

            $rispostaVerifica = $this->hub->verifica($token);
            if (! $rispostaVerifica->successful()) {
                return $this->inattesa('verifica', $rispostaVerifica);
            }
        } catch (HubUnavailable $e) {
            return $this->irraggiungibile($e);
        }

        $io = $this->corpo($rispostaIo);
        $verifica = $this->corpo($rispostaVerifica);

        if (! isset($io['id'])) {
            return $this->inattesa('io', $rispostaIo);
        }

        // Due cose diverse, due messaggi diversi (contratto §6, verifica).
        if (! ($verifica['autorizzato'] ?? false)) {
            return HubLoginResult::di(HubLoginResult::NON_AUTORIZZATO);
        }

        if (! ($verifica['abilitato'] ?? false)) {
            return HubLoginResult::di(HubLoginResult::NON_ABILITATO);
        }

        // Un'installazione per cliente, come in Contract: la chiave del
        // modulo è la stessa per tutte le installazioni di Growth, quindi
        // la licenza dice solo che la persona può usare Growth, non questo.
        if (! $this->delCliente($io)) {
            return HubLoginResult::di(HubLoginResult::ALTRO_CLIENTE);
        }

        $user = $this->rigaLocale($io, $verifica);

        $this->sessione->store($gettoni, (bool) ($io['amministratore'] ?? false));

        return HubLoginResult::entrato($user);
    }

    /**
     * La persona lavora per il cliente di questa installazione?
     *
     * Il cliente lo dice `FIANCA_HUB_CLIENTE_ID` o, in mancanza, l'anagrafica
     * letta con la credenziale d'installazione. Finché nessuno dei due lo
     * sa (installazione appena messa su) si lascia entrare: lo staff FIANCA
     * sempre, perché assiste tutti.
     *
     * @param  array<string, mixed>  $io
     */
    private function delCliente(array $io): bool
    {
        if ((bool) ($io['staff'] ?? false)) {
            return true;
        }

        $atteso = config('fianca.hub.cliente_id') ?? Cache::get(HubSyncRegistry::CLIENTE);

        // Finché l'installazione non sa di quale cliente è, NON si lascia
        // entrare chiunque: la chiave del modulo è la stessa per tutte le
        // installazioni di Growth, quindi senza questo controllo entrerebbe
        // qualunque persona di qualunque azienda con una licenza Growth.
        // Va impostato FIANCA_HUB_CLIENTE_ID prima di accendere l'accesso, o
        // fatta girare la sincronizzazione dell'anagrafica.
        if ($atteso === null) {
            return false;
        }

        $cliente = is_array($io['cliente'] ?? null) ? ($io['cliente']['id'] ?? null) : null;

        return (int) ($cliente ?? $io['cliente_id'] ?? 0) === (int) $atteso;
    }

    /**
     * @param  array<string, mixed>  $io
     * @param  array<string, mixed>  $verifica
     */
    private function rigaLocale(array $io, array $verifica): User
    {
        // Lo staff FIANCA si riconosce SOLO dal flag `staff` dell'identità,
        // mai dal campo `ruolo` dell'abilitazione: quel campo è testo libero
        // scritto da chi amministra un'azienda cliente, che potrebbe scrivere
        // «staff» e ottenere il superamministratore.
        $staff = (bool) ($io['staff'] ?? false);

        return DB::transaction(function () use ($io, $verifica, $staff): User {
            $hubId = (int) $io['id'];
            $email = (string) ($io['email'] ?? '');

            $user = User::withoutGlobalScopes()->where('hub_utente_id', $hubId)->first();
            $agganciato = false;

            if ($user === null && $email !== '' && ! $staff) {
                // Aggancio una tantum di chi c'era prima dell'hub, per email.
                // Mai verso un'utenza privilegiata (superadmin): un utente
                // dell'hub con quell'email ne prenderebbe il posto. Quelle
                // utenze si agganciano solo per flag `staff` dell'identità.
                $user = User::withoutGlobalScopes()
                    ->whereNull('hub_utente_id')
                    ->where('email', $email)
                    ->where('role', '!=', UserRole::Superadmin->value)
                    ->first();
                $agganciato = $user !== null;
            }

            $nuovo = $user === null;
            $user ??= new User;

            $user->forceFill([
                'hub_utente_id' => $hubId,
                'name' => (string) (($io['nome'] ?? null) ?: ($user->name ?: $email)),
                'email' => $email,
            ]);

            if (! $staff) {
                $user->forceFill(['tenant_id' => $this->studio($io, $user)->id]);
            }

            if ($nuovo) {
                $user->forceFill(['password' => null, 'must_change_password' => false]);
            } elseif ($agganciato) {
                // Chi c'era come cliente locale ed entra ora dall'hub non usa
                // più la password locale: la si azzera e si chiudono le sue
                // sessioni locali già aperte (`sessioni_valide_da`), così la
                // vecchia porta locale si chiude nello stesso istante.
                $user->forceFill([
                    'password' => null,
                    'must_change_password' => false,
                    'sessioni_valide_da' => now(),
                ]);
            }

            $user->save();

            $this->allineaRuolo($user, $verifica, $staff);

            if ($nuovo || $agganciato) {
                $this->audit->log(
                    action: AuditAction::HubUserLinked,
                    subject: $user,
                    meta: ['hub_utente_id' => $hubId, 'nuovo' => $nuovo],
                    actor: $user,
                );
            }

            return $user;
        });
    }

    /**
     * Il ruolo è di Growth, ma lo conserva l'hub sull'abilitazione: chi lo
     * cambia da qui lo scrive anche lì (`UserProvisioningService`), e al
     * login vale quello dell'hub. Una parola che Growth non conosce non
     * cambia niente: meglio il ruolo di prima che un ruolo inventato.
     *
     * @param  array<string, mixed>  $verifica
     */
    private function allineaRuolo(User $user, array $verifica, bool $staff): void
    {
        $ruolo = $staff
            ? UserRole::Superadmin
            : UserRole::tryFrom((string) ($verifica['ruolo'] ?? ''));

        // Il superadmin non si riceve da un'abilitazione: solo lo staff FIANCA.
        if ($ruolo === UserRole::Superadmin && ! $staff) {
            $ruolo = null;
        }

        if ($ruolo !== null && $user->role !== $ruolo) {
            $user->forceFill(['role' => $ruolo])->save();
        }
    }

    /**
     * Lo studio di Growth = il cliente dell'hub che ha la licenza.
     *
     * Se nessuno studio è ancora legato a quel cliente: quello della persona
     * agganciata (lo studio che c'era prima dell'hub), altrimenti uno nuovo.
     *
     * @param  array<string, mixed>  $io
     */
    private function studio(array $io, User $user): Tenant
    {
        $cliente = is_array($io['cliente'] ?? null) ? $io['cliente'] : [];
        $clienteId = (int) ($cliente['id'] ?? $io['cliente_id'] ?? 0);

        $studio = Tenant::query()->where('hub_cliente_id', $clienteId)->first();
        if ($studio !== null) {
            return $studio;
        }

        if ($user->exists && filled($user->tenant_id)) {
            $esistente = Tenant::query()->find($user->tenant_id);
            if ($esistente !== null && $esistente->hub_cliente_id === null) {
                $esistente->forceFill(['hub_cliente_id' => $clienteId])->save();

                return $esistente;
            }
        }

        $nome = (string) (($cliente['ragione_sociale'] ?? null) ?: 'Cliente FIANCA '.$clienteId);
        $id = Tenant::normalizeId($nome) ?: 'hub-'.$clienteId;
        if (Tenant::query()->whereKey($id)->exists()) {
            $id = Tenant::normalizeId($id.'-'.$clienteId);
        }

        $studio = new Tenant;
        $studio->forceFill([
            'id' => $id,
            'name' => $nome,
            'vat_number' => $cliente['partita_iva'] ?? null,
            'is_active' => true,
            'hub_cliente_id' => $clienteId,
        ])->save();

        return $studio;
    }

    /**
     * @return array<string, mixed>
     */
    private function corpo(Response $risposta): array
    {
        $json = $risposta->json();

        return is_array($json) ? $json : [];
    }

    private function irraggiungibile(HubUnavailable $e): HubLoginResult
    {
        Log::warning('Hub FIANCA non raggiungibile all\'accesso', ['errore' => $e->getMessage()]);

        return HubLoginResult::di(HubLoginResult::HUB_IRRAGGIUNGIBILE);
    }

    private function inattesa(string $passo, Response $risposta): HubLoginResult
    {
        Log::error('Risposta inattesa dall\'hub FIANCA', ['passo' => $passo, 'stato' => $risposta->status()]);

        return HubLoginResult::di(HubLoginResult::RISPOSTA_INATTESA);
    }
}
