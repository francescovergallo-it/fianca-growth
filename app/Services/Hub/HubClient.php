<?php

namespace App\Services\Hub;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Le chiamate all'hub FIANCA, e nient'altro.
 *
 * Ogni chiamata porta l'identità del modulo (X-Modulo-Codice,
 * X-Modulo-Api-Key) e, quando c'è una persona davanti, il suo gettone.
 * Questa classe non decide niente: restituisce le risposte, e la
 * traduzione in esiti sta in `HubAuthenticator`.
 *
 * Una rete che non risponde diventa una `HubUnavailable`: chi chiama deve
 * poter dire «l'hub non risponde» invece di «credenziali sbagliate».
 */
class HubClient
{
    public function login(string $email, string $password): Response
    {
        return $this->post('/api/auth/login', ['email' => $email, 'password' => $password]);
    }

    public function totp(string $sfida, string $codice): Response
    {
        return $this->post('/api/auth/totp', ['sfida' => $sfida, 'codice' => $codice]);
    }

    public function refresh(string $refreshToken): Response
    {
        return $this->post('/api/auth/refresh', ['refresh_token' => $refreshToken]);
    }

    public function logout(string $token): Response
    {
        return $this->post('/api/auth/logout', [], $token);
    }

    public function io(string $token): Response
    {
        return $this->get('/api/auth/io', $token);
    }

    public function verifica(string $token): Response
    {
        return $this->get('/api/licenza/verifica', $token);
    }

    /**
     * Chi ha smesso di poter entrare (contratto, §6). Con la credenziale
     * d'installazione: la chiama un processo di fondo, non una persona.
     */
    public function revoche(?string $dopo): Response
    {
        return $this->sendInstallazione('get', '/api/revoche', $dopo === null ? [] : ['dopo' => $dopo]);
    }

    /** L'anagrafica del cliente di questa installazione (contratto, §6). */
    public function anagrafica(): Response
    {
        return $this->sendInstallazione('get', '/api/cliente/anagrafica', []);
    }

    // ------------------------------------------------------------------
    // AI (AVVISO_MODULI_ai.md): sempre dall'hub, mai diretta al fornitore.
    // ------------------------------------------------------------------

    /** L'AI c'è per questo cliente su Growth? */
    public function aiStato(string $token): Response
    {
        return $this->get('/api/ai/stato', $token);
    }

    /**
     * Una richiesta all'AI con il gettone della persona collegata.
     *
     * @param  array<string, mixed>  $corpo
     */
    public function aiEsegui(string $token, array $corpo, int $timeout): Response
    {
        return $this->sendCon('post', '/api/ai/esegui', $corpo, $token, null, $timeout);
    }

    /**
     * La stessa richiesta da un lavoro in coda: con la delega della persona
     * che l'ha avviato, senza il suo gettone.
     *
     * @param  array<string, mixed>  $corpo
     */
    public function aiDelegatoEsegui(string $delega, array $corpo, int $timeout): Response
    {
        return $this->sendCon('post', '/api/ai/delegato/esegui', $corpo, null, $delega, $timeout);
    }

    /** Chiede una delega breve per un lavoro che va in coda. */
    public function aiDelega(string $token, int $ore, float $tettoEur): Response
    {
        return $this->post('/api/ai/delega', ['ore' => $ore, 'tetto_eur' => $tettoEur], $token);
    }

    /** Restituisce la delega a lavoro finito. Risponde sempre 200. */
    public function aiRevocaDelega(string $delega): Response
    {
        return $this->sendCon('delete', '/api/ai/delega', [], null, $delega, null);
    }

    /** Un indirizzo dell'hub che apre la persona con il suo browser (contratto §4bis). */
    public static function pagina(string $percorso): string
    {
        return config('fianca.hub.url').'/'.ltrim($percorso, '/');
    }

    public static function configurato(): bool
    {
        return filled(config('fianca.hub.modulo_chiave')) && filled(config('fianca.hub.modulo_codice'));
    }

    public static function installazioneConfigurata(): bool
    {
        return self::configurato() && filled(config('fianca.hub.installazione'));
    }

    /**
     * La credenziale d'installazione (§6bis) al posto del gettone di una
     * persona. Come in Contract: un'installazione per cliente, la credenziale
     * nel .env. Apre solo le rotte in lettura e il rapporto di salute.
     *
     * @param  array<string, mixed>  $data
     */
    private function sendInstallazione(string $method, string $path, array $data): Response
    {
        if (! self::installazioneConfigurata()) {
            throw new HubUnavailable('Manca la credenziale d\'installazione (FIANCA_INSTALLAZIONE_TOKEN).');
        }

        try {
            return $this->request(null)
                ->withHeaders(['X-Installazione-Token' => (string) config('fianca.hub.installazione')])
                ->{$method}(config('fianca.hub.url').$path, $data);
        } catch (ConnectionException $e) {
            throw new HubUnavailable('L\'hub FIANCA non risponde.', previous: $e);
        }
    }

    private function get(string $path, ?string $token = null): Response
    {
        return $this->send('get', $path, [], $token);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function post(string $path, array $data, ?string $token = null): Response
    {
        return $this->send('post', $path, $data, $token);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function send(string $method, string $path, array $data, ?string $token): Response
    {
        if (! self::configurato()) {
            throw new HubUnavailable('Manca la chiave del modulo (FIANCA_MODULO_CHIAVE).');
        }

        try {
            return $this->request($token)->{$method}(config('fianca.hub.url').$path, $data);
        } catch (ConnectionException $e) {
            throw new HubUnavailable('L\'hub FIANCA non risponde.', previous: $e);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function sendCon(string $method, string $path, array $data, ?string $token, ?string $delega, ?int $timeout): Response
    {
        if (! self::configurato()) {
            throw new HubUnavailable('Manca la chiave del modulo (FIANCA_MODULO_CHIAVE).');
        }

        $richiesta = $this->request($token);
        if ($delega !== null) {
            $richiesta = $richiesta->withHeaders(['X-Ai-Delega' => $delega]);
        }
        if ($timeout !== null) {
            $richiesta = $richiesta->timeout($timeout);
        }

        try {
            return $richiesta->{$method}(config('fianca.hub.url').$path, $data);
        } catch (ConnectionException $e) {
            throw new HubUnavailable('L\'hub FIANCA non risponde.', previous: $e);
        }
    }

    private function request(?string $token): PendingRequest
    {
        $request = Http::acceptJson()
            ->asJson()
            ->timeout((int) config('fianca.hub.timeout', 10))
            ->withHeaders([
                'X-Modulo-Codice' => (string) config('fianca.hub.modulo_codice'),
                'X-Modulo-Api-Key' => (string) config('fianca.hub.modulo_chiave'),
            ]);

        // Per chi lavora questa installazione: lo staff dell'hub che entra
        // qui usa l'AI e il credito di questo cliente, non del suo (dal
        // 20/12/2026). L'hub lo accetta solo dallo staff e solo verso un
        // cliente con licenza del modulo.
        $cliente = config('fianca.hub.cliente_id');
        if ($cliente !== null) {
            $request = $request->withHeaders(['X-Fianca-Cliente' => (string) $cliente]);
        }

        return $token === null ? $request : $request->withToken($token);
    }
}
