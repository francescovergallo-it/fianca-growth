<?php

namespace App\Services\Tenancy;

use App\Enums\UserRole;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Di quale studio sono i dati di questa richiesta.
 *
 * Un solo punto di risoluzione, in un singleton: prima la risposta stava in
 * una proprietà statica dentro il trait, cioè una per ogni modello, con una
 * query a testa e nessun modo di forzarla da fuori.
 *
 * Il bug che chiude
 * -----------------
 * La vecchia risoluzione leggeva il tenant **dall'azienda collegata
 * all'utente** (`users.client_id` → `clients.tenant_id`). Gli utenti dello
 * staff non hanno un'azienda collegata, quindi quel join restituiva null e
 * tutti — ogni operatore di ogni studio — risultavano sul tenant `default`.
 * Con il filtro spento non si vedeva; accendendolo, lo staff del secondo
 * studio non avrebbe visto **niente** e lo staff del primo avrebbe visto
 * tutto. Ora il tenant è una colonna su `users`.
 *
 * Fuori da una richiesta non si filtra
 * ------------------------------------
 * Senza utente autenticato — comandi pianificati, job in coda — `tenantId()`
 * restituisce `null` e il filtro **non si applica**. È deliberato: il digest
 * notturno e il ricalcolo degli avvisi devono attraversare tutti gli studi.
 * L'alternativa (filtrare su `default`) farebbe sparire in silenzio i dati di
 * tutti gli altri studi da ogni comando pianificato — e un comando che gira
 * senza errori su metà dei dati non si nota.
 *
 * Il prezzo è che un job che **scrive** deve sapere di chi sono i dati:
 * `runAs()` serve a quello, e lo stamp alla creazione risale al genitore.
 */
class TenantContext
{
    /** Nessun utente: nessuno studio, nessun ruolo. Mai messo in cache. */
    private const NESSUNO = ['tenant_id' => null, 'role' => null];

    /** @var array{tenant_id: string|null, role: string|null}|null */
    private ?array $resolved = null;

    private ?string $override = null;

    /**
     * Risoluzione in corso.
     *
     * Serve a rompere un anello: `users` e' una tabella filtrata per studio,
     * quindi recuperare l'utente autenticato fa scattare il global scope, che
     * per decidere chiede chi e' l'utente autenticato. Durante la risoluzione
     * non si filtra - ed e' anche corretto nel merito: il proprio utente si
     * deve poter leggere comunque.
     */
    private bool $resolving = false;

    /**
     * Il tenant corrente, o null se non c'è (console, coda, utente anonimo).
     */
    public function tenantId(): ?string
    {
        if ($this->override !== null) {
            return $this->override;
        }

        return $this->resolve()['tenant_id'];
    }

    /**
     * Questa richiesta vede tutti gli studi?
     *
     * Solo il superadmin, e solo quando non è dentro un `runAs()`: dentro un
     * contesto forzato il vincolo vale anche per lui, altrimenti un comando
     * eseguito «come studio 2» da un superadmin scriverebbe altrove.
     */
    public function bypassesScope(): bool
    {
        if ($this->override !== null) {
            return false;
        }

        return $this->resolve()['role'] === UserRole::Superadmin->value;
    }

    /**
     * Esegue il blocco come se fossimo dentro uno studio preciso.
     *
     * Per job e comandi che lavorano sui dati di un cliente: senza, le query
     * non sarebbero filtrate e le righe create finirebbero sul tenant di
     * default.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function runAs(string $tenantId, callable $callback): mixed
    {
        if (trim($tenantId) === '') {
            throw new RuntimeException('runAs() richiede un tenant: la stringa vuota non è uno studio.');
        }

        $precedente = $this->override;
        $this->override = $tenantId;

        try {
            return $callback();
        } finally {
            // `finally` e non una riga dopo la chiamata: un'eccezione dentro
            // il callback lascerebbe il contesto forzato acceso per tutto il
            // resto del processo, e in un worker di coda questo vuol dire le
            // richieste successive scritte sullo studio sbagliato.
            $this->override = $precedente;
        }
    }

    /**
     * Dimentica la risoluzione in cache.
     *
     * Serve nei test (cambio di utente autenticato a metà) e nei worker a
     * processo lungo fra due job.
     */
    public function forget(): void
    {
        $this->resolved = null;
        $this->override = null;
    }

    public function defaultTenantId(): string
    {
        return (string) config('fianca.default_tenant', 'default');
    }

    /**
     * @return array{tenant_id: string|null, role: string|null}
     */
    private function resolve(): array
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        if ($this->resolving) {
            return self::NESSUNO;
        }

        $this->resolving = true;

        try {
            $userId = auth()->id();

            /*
             * «Nessun utente» NON si mette in cache.
             *
             * Era il bug piu' grave di questo blocco. La configurazione per
             * studio viene riversata all'avvio dell'applicazione, cioe' prima
             * che la richiesta risolva l'autenticazione: a quel punto non c'e'
             * nessun utente. Mettendo in cache quel risultato, per tutto il
             * resto della richiesta il tenant corrente restava null - e con
             * tenant null il filtro **non si applica**. L'isolamento sarebbe
             * stato spento su ogni richiesta web, con i test a posto perche'
             * azzerano il contesto a mano prima di autenticarsi.
             */
            if ($userId === null) {
                return self::NESSUNO;
            }

            /*
             * Query grezza, non Eloquent: leggere un modello qui dentro
             * farebbe rientrare il global scope mentre lo si sta risolvendo.
             */
            $row = DB::table('users')
                ->where('id', $userId)
                ->first(['tenant_id', 'role']);

            return $this->resolved = [
                'tenant_id' => filled($row->tenant_id ?? null)
                    ? (string) $row->tenant_id
                    : $this->defaultTenantId(),
                'role' => $row->role ?? null,
            ];
        } finally {
            $this->resolving = false;
        }
    }
}
