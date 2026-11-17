<?php

namespace App\Console\Commands;

use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramLinkService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Gestione del canale Telegram da riga di comando.
 *
 * Serve in tre momenti in cui l'interfaccia non basta:
 *
 * - **registrare il webhook** dopo un rilascio o un cambio di dominio. Il
 *   segreto va mandato a Telegram, e farlo a mano con `curl` significa
 *   incollare il token in una cronologia di shell;
 * - **revocare un canale** quando chi dovrebbe farlo non può entrare. Vale lo
 *   stesso ragionamento di `fianca:disable-2fa`: se l'accesso è il problema,
 *   la soluzione non può richiedere l'accesso;
 * - **vedere chi ha un canale aperto**, che è la prima domanda dopo un
 *   telefono perso.
 */
#[Signature('fianca:telegram {--set-webhook : Registra il webhook con il segreto} {--test : Prova il token del bot} {--list : Elenca i canali collegati} {--revoke= : Revoca il canale di un utente (email)}')]
#[Description('Canale Telegram: registra il webhook, prova il bot, elenca o revoca i canali collegati')]
class TelegramChannel extends Command
{
    public function handle(TelegramClient $client, TelegramLinkService $links): int
    {
        $almenoUna = $this->option('set-webhook')
            || $this->option('test')
            || $this->option('list')
            || $this->option('revoke') !== null;

        if (! $almenoUna) {
            $this->warn('Indica cosa fare: --set-webhook, --test, --list, --revoke=email.');

            return self::INVALID;
        }

        if ($this->option('test')) {
            $esito = $client->testConnection();
            $esito['ok'] ? $this->info($esito['message']) : $this->error($esito['message']);
        }

        if ($this->option('set-webhook') && $this->setWebhook($client) === self::FAILURE) {
            return self::FAILURE;
        }

        if ($this->option('list')) {
            $this->listLinks();
        }

        $email = $this->option('revoke');

        if ($email !== null && $this->revoke($links, (string) $email) === self::FAILURE) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function setWebhook(TelegramClient $client): int
    {
        $url = rtrim((string) config('app.url'), '/').'/telegram/webhook';
        $secret = (string) config('telegram.webhook_secret');

        $esito = $client->setWebhook($url, $secret);

        if (! $esito['ok']) {
            $this->error($esito['message']);

            return self::FAILURE;
        }

        $this->info($esito['message']);

        return self::SUCCESS;
    }

    private function listLinks(): void
    {
        $righe = TelegramLink::query()
            ->with('user:id,name,email')
            ->whereNotNull('chat_id')
            ->get()
            ->map(fn (TelegramLink $link): array => [
                $link->user->email,
                $link->chat_username ?? 'senza nome utente',
                $link->isActive() ? 'attivo' : 'scaduto',
                $link->confirmed_until?->format('d/m/Y') ?? '—',
                (string) $link->messages_count,
            ])
            ->all();

        if ($righe === []) {
            $this->line('Nessun canale Telegram collegato.');

            return;
        }

        $this->table(
            ['Utente', 'Chat', 'Stato', 'Riconferma entro', 'Domande'],
            $righe
        );
    }

    private function revoke(TelegramLinkService $links, string $email): int
    {
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error('Nessun utente con questa email.');

            return self::FAILURE;
        }

        if (! $links->revoke($user, null, 'revoca da riga di comando')) {
            $this->warn($user->name.' non ha un canale Telegram collegato.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Canale revocato per %s. Per riaprirlo dovrà generare un codice nuovo.',
            $user->name
        ));

        return self::SUCCESS;
    }
}
