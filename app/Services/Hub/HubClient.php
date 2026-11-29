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

    public function persone(string $token): Response
    {
        return $this->get('/api/cliente/utenti', $token);
    }

    /**
     * Invita una persona. L'hub crea l'utenza senza password e le manda
     * l'invito per sceglierla sull'hub: la password non passa da qui.
     */
    public function invita(string $token, string $nome, string $email, string $ruolo): Response
    {
        return $this->post('/api/cliente/utenti', ['nome' => $nome, 'email' => $email, 'ruolo' => $ruolo], $token);
    }

    public function abilita(string $token, int $hubUtenteId, string $ruolo): Response
    {
        return $this->send('put', "/api/cliente/utenti/{$hubUtenteId}/abilitazione", ['ruolo' => $ruolo], $token);
    }

    public function disabilita(string $token, int $hubUtenteId): Response
    {
        return $this->send('delete', "/api/cliente/utenti/{$hubUtenteId}/abilitazione", [], $token);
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

    private function request(?string $token): PendingRequest
    {
        $request = Http::acceptJson()
            ->asJson()
            ->timeout((int) config('fianca.hub.timeout', 10))
            ->withHeaders([
                'X-Modulo-Codice' => (string) config('fianca.hub.modulo_codice'),
                'X-Modulo-Api-Key' => (string) config('fianca.hub.modulo_chiave'),
            ]);

        return $token === null ? $request : $request->withToken($token);
    }
}
