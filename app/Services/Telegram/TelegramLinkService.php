<?php

namespace App\Services\Telegram;

use App\Enums\AuditAction;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * L'abbinamento fra una chat Telegram e un utente.
 *
 * Il punto di tutto il canale è qui. Un `chat_id` non è un'autenticazione: è
 * un numero legato a una SIM, e il SIM swap è un attacco ordinario. Quindi
 * l'autorizzazione non nasce sul canale, **deriva** da un accesso forte:
 *
 * 1. l'utente, già dentro FIANCA con password e secondo fattore superati,
 *    genera un codice monouso valido pochi minuti;
 * 2. lo manda al bot;
 * 3. il bot lo verifica, lo consuma, e registra `chat_id → user_id`.
 *
 * Due scelte che sembrano dettagli e non lo sono:
 *
 * - **solo staff.** Un utente cliente su Telegram sarebbe una seconda porta
 *   sull'Area Cliente con autenticazione più debole della prima, e l'Area
 *   Cliente è il perimetro su cui ci sono più difese. Non si indebolisce da un
 *   lato;
 * - **il secondo fattore deve essere attivo.** Generare il codice da una
 *   sessione che non ha superato il 2FA significherebbe che il canale vale
 *   quanto la sola password, e il 2FA diventerebbe aggirabile passando da
 *   Telegram.
 */
class TelegramLinkService
{
    /**
     * Lunghezza del codice monouso.
     *
     * Otto caratteri su un alfabeto senza ambiguità: va letto da uno schermo
     * e ridigitato su un telefono, e `0`/`O` o `1`/`l` producono tentativi
     * falliti che sembrano un guasto.
     */
    private const CODE_LENGTH = 8;

    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(private readonly AuditLogger $audit) {}

    public function isEnabled(): bool
    {
        return (bool) config('telegram.enabled', false)
            && filled(config('telegram.bot_token'));
    }

    /**
     * Chi può avere un canale Telegram.
     *
     * Il controllo è un metodo e non una riga sparsa nel controller: è la
     * stessa domanda che si fa il webhook quando risolve una chat, e due
     * risposte diverse sarebbero un buco.
     */
    public function mayUseChannel(User $user): bool
    {
        if (! $user->isAdmin() && ! ($user->role?->isScopedToAssignments() ?? false)) {
            return false;
        }

        // Mai gli utenti cliente, nemmeno se un giorno il ruolo cambiasse
        // forma: il controllo è esplicito.
        if ($user->isClientUser()) {
            return false;
        }

        return $user->hasTwoFactorEnabled();
    }

    /**
     * Genera il codice monouso. Restituisce il codice in chiaro **una volta**.
     *
     * A database resta solo l'hash: non serve poterlo rileggere, serve poterlo
     * verificare. Vale lo stesso ragionamento dei codici di recupero del
     * secondo fattore.
     */
    public function startEnrolment(User $user): string
    {
        if (! $this->isEnabled()) {
            throw new RuntimeException('Il canale Telegram non è configurato.');
        }

        if (! $this->mayUseChannel($user)) {
            throw new RuntimeException(
                'Il canale Telegram è riservato allo staff con secondo fattore attivo.'
            );
        }

        $codice = $this->generateCode();

        $link = TelegramLink::query()->firstOrNew(['user_id' => $user->id]);

        $link->fill([
            'code_hash' => Hash::make($codice),
            'code_expires_at' => now()->addMinutes(
                max(1, (int) config('telegram.enrolment.code_ttl_minutes', 10))
            ),
            'code_attempts' => 0,
        ])->save();

        $this->audit->log(
            action: AuditAction::TelegramLinkCodeIssued,
            subject: $user,
            meta: ['canale' => 'telegram'],
            actor: $user,
        );

        return $codice;
    }

    /**
     * Consuma un codice e collega la chat.
     *
     * Il codice si cerca fra quelli **non scaduti**, e si confronta con
     * `Hash::check` su ogni candidato: sono pochi (uno per utente che ha
     * appena premuto il pulsante) e un indice sul codice richiederebbe di
     * salvarlo in chiaro.
     */
    public function confirm(string $code, string $chatId, ?string $username = null): ?User
    {
        $code = $this->normalizeCode($code);

        if ($code === '') {
            return null;
        }

        $candidati = TelegramLink::query()
            ->whereNotNull('code_hash')
            ->where('code_expires_at', '>', now())
            ->with('user')
            ->get();

        foreach ($candidati as $link) {
            if (! Hash::check($code, (string) $link->code_hash)) {
                continue;
            }

            $user = $link->user;

            // Il permesso si ricontrolla al momento del collegamento: fra la
            // generazione del codice e l'uso il ruolo può essere cambiato.
            if ($user === null || ! $this->mayUseChannel($user)) {
                $this->invalidate($link);

                return null;
            }

            /*
             * Una chat già collegata a un ALTRO utente non si riassegna.
             *
             * Succede se due persone usano lo stesso telefono. Riassegnarla
             * farebbe uscire i dati del primo utente verso il secondo senza
             * che nessuno dei due se ne accorga.
             */
            $altra = TelegramLink::query()
                ->where('chat_id', $chatId)
                ->where('user_id', '!=', $user->id)
                ->exists();

            if ($altra) {
                return null;
            }

            $link->fill([
                'chat_id' => $chatId,
                'chat_username' => $username,
                'code_hash' => null,
                'code_expires_at' => null,
                'code_attempts' => 0,
                'linked_at' => now(),
                'confirmed_until' => $this->nextConfirmation(),
            ])->save();

            $this->audit->log(
                action: AuditAction::TelegramLinkConfirmed,
                subject: $user,
                meta: [
                    'canale' => 'telegram',
                    'chat' => $username ?? 'senza nome utente',
                    'valido_fino_al' => $link->confirmed_until?->toDateString(),
                ],
                actor: $user,
            );

            return $user;
        }

        return null;
    }

    /**
     * L'utente dietro una chat, se il canale è attivo.
     *
     * Restituisce `null` anche per un canale **scaduto**: il canale non
     * risponde fino alla riconferma. La distinzione fra «mai collegato» e
     * «scaduto» la fa il chiamante guardando il link, perché il messaggio da
     * dare è diverso.
     */
    public function resolve(string $chatId): ?User
    {
        $link = $this->linkFor($chatId);

        if ($link === null || ! $link->isActive()) {
            return null;
        }

        $user = $link->user;

        // Il permesso si ricontrolla a ogni messaggio, non solo al
        // collegamento: un ruolo cambiato o un secondo fattore disattivato
        // devono chiudere il canale subito, non alla prossima riconferma.
        if ($user === null || ! $this->mayUseChannel($user)) {
            return null;
        }

        return $user;
    }

    public function linkFor(string $chatId): ?TelegramLink
    {
        return TelegramLink::query()->where('chat_id', $chatId)->with('user')->first();
    }

    public function linkOf(User $user): ?TelegramLink
    {
        return TelegramLink::query()->where('user_id', $user->id)->first();
    }

    /**
     * Chiude il canale.
     *
     * La riga si **elimina** invece di marcarla: un collegamento revocato che
     * resta a database è un `chat_id` autorizzato in attesa di un errore di
     * query. Il fatto resta nel registro degli accessi, che è il posto giusto
     * per la storia.
     */
    public function revoke(User $user, ?User $actor = null, string $reason = 'revoca manuale'): bool
    {
        $link = $this->linkOf($user);

        if ($link === null) {
            return false;
        }

        $chat = $link->chat_username ?? $link->chat_id;

        $link->delete();

        $this->audit->log(
            action: AuditAction::TelegramLinkRevoked,
            subject: $user,
            meta: [
                'canale' => 'telegram',
                'chat' => $chat ?? 'nessuna',
                'motivo' => $reason,
            ],
            actor: $actor ?? $user,
        );

        return true;
    }

    /**
     * Registra un tentativo di codice sbagliato su una chat.
     *
     * Serve a non trasformare il bot in un oracolo su cui provare codici: con
     * otto caratteri servirebbero molti tentativi, ma «molti» non è «nessuno».
     */
    public function tooManyAttempts(string $chatId): bool
    {
        $tetto = max(1, (int) config('telegram.enrolment.max_code_attempts', 5));
        $chiave = 'telegram:code-attempts:'.sha1($chatId);

        $tentativi = (int) cache()->get($chiave, 0);

        if ($tentativi >= $tetto) {
            return true;
        }

        cache()->put($chiave, $tentativi + 1, now()->addHour());

        return false;
    }

    /**
     * Rinnova la conferma di un canale attivo.
     */
    public function reconfirm(User $user): bool
    {
        $link = $this->linkOf($user);

        if ($link === null || $link->chat_id === null) {
            return false;
        }

        $link->update(['confirmed_until' => $this->nextConfirmation()]);

        return true;
    }

    private function nextConfirmation(): Carbon
    {
        return now()->addDays(
            max(1, (int) config('telegram.enrolment.reconfirm_days', 90))
        );
    }

    private function invalidate(TelegramLink $link): void
    {
        $link->update([
            'code_hash' => null,
            'code_expires_at' => null,
            'code_attempts' => 0,
        ]);
    }

    private function generateCode(): string
    {
        $codice = '';

        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $codice .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $codice;
    }

    /**
     * Normalizza il codice ricevuto.
     *
     * Si digita su un telefono: maiuscole, spazi e trattini vanno tolti prima
     * del confronto, altrimenti «abc-1234» risulterebbe sbagliato pur essendo
     * giusto.
     */
    private function normalizeCode(string $code): string
    {
        return Str::upper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($code)));
    }
}
