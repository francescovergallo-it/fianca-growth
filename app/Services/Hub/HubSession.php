<?php

namespace App\Services\Hub;

use Illuminate\Contracts\Session\Session;

/**
 * I gettoni dell'hub di chi è collegato, nella sua sessione.
 *
 * In sessione e non a database: valgono quanto la sessione, e alla chiusura
 * del browser o all'uscita spariscono con lei. La sessione di Laravel è già
 * lato server; il cookie porta solo il suo identificativo.
 */
class HubSession
{
    private const KEY = 'hub';

    public function __construct(private Session $session) {}

    /**
     * @param  array<string, mixed>  $gettoni  La risposta di login/totp/refresh.
     */
    public function store(array $gettoni, bool $amministratore): void
    {
        $this->session->put(self::KEY, [
            'access_token' => (string) $gettoni['access_token'],
            'refresh_token' => $gettoni['refresh_token'] ?? null,
            'scade_at' => now()->addSeconds((int) ($gettoni['expires_in'] ?? 3600))->getTimestamp(),
            'verificato_at' => now()->getTimestamp(),
            'acceso_at' => now()->getTimestamp(),
            'amministratore' => $amministratore,
        ]);
    }

    /**
     * @param  array<string, mixed>  $gettoni
     */
    public function rinnova(array $gettoni): void
    {
        $dati = $this->dati();
        $dati['access_token'] = (string) $gettoni['access_token'];
        $dati['refresh_token'] = $gettoni['refresh_token'] ?? $dati['refresh_token'] ?? null;
        $dati['scade_at'] = now()->addSeconds((int) ($gettoni['expires_in'] ?? 3600))->getTimestamp();
        $this->session->put(self::KEY, $dati);
    }

    public function segnaVerificato(): void
    {
        $dati = $this->dati();
        $dati['verificato_at'] = now()->getTimestamp();
        $this->session->put(self::KEY, $dati);
    }

    public function presente(): bool
    {
        return filled($this->dati()['access_token'] ?? null);
    }

    public function token(): ?string
    {
        return $this->dati()['access_token'] ?? null;
    }

    public function refreshToken(): ?string
    {
        return $this->dati()['refresh_token'] ?? null;
    }

    public function scaduto(): bool
    {
        return (int) ($this->dati()['scade_at'] ?? 0) <= now()->getTimestamp();
    }

    public function daRiverificare(): bool
    {
        $minuti = (int) config('fianca.hub.riverifica_minuti', 5);

        return (int) ($this->dati()['verificato_at'] ?? 0) <= now()->subMinutes($minuti)->getTimestamp();
    }

    /** Quando è iniziata questa sessione: le revoche successive la chiudono. */
    public function accesoAt(): int
    {
        return (int) ($this->dati()['acceso_at'] ?? 0);
    }

    /** Chi gestisce le persone del cliente sull'hub: non è il ruolo «admin» di Growth. */
    public function amministratore(): bool
    {
        return (bool) ($this->dati()['amministratore'] ?? false);
    }

    public function dimentica(): void
    {
        $this->session->forget(self::KEY);
    }

    /**
     * @return array<string, mixed>
     */
    private function dati(): array
    {
        $dati = $this->session->get(self::KEY);

        return is_array($dati) ? $dati : [];
    }
}
