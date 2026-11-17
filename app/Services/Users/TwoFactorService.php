<?php

namespace App\Services\Users;

use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;

/**
 * Autenticazione a due fattori: segreti, codici, recupero.
 *
 * Unico punto di scrittura delle colonne `two_factor_*`, come per il resto
 * della baseline: nessun controller tocca il segreto o i codici di recupero
 * direttamente.
 *
 * Perché non Laravel Fortify
 * --------------------------
 * Fortify porta il proprio scaffolding di autenticazione: login,
 * registrazione, reset password, conferma password. La piattaforma usa Breeze
 * con rotte personalizzate, la registrazione pubblica è disattivata e
 * `ForcePasswordChange` intercetta già la navigazione. Installarlo avrebbe
 * significato disattivare metà delle sue funzioni e riconciliare due sistemi
 * che si sovrappongono: più codice da capire, non meno. Qui servono una
 * libreria TOTP, un middleware e tre colonne.
 *
 * Due decisioni che si discostano dal comportamento di Fortify, entrambe
 * verso una maggiore prudenza:
 *
 * 1. **i codici di recupero sono hashati**, non cifrati. Un codice di
 *    recupero vale una password; cifrato con una chiave che sta sullo stesso
 *    server, in un database rubato è utilizzabile. Hashati non si possono
 *    ri-mostrare, e questo è voluto: si vedono una volta sola;
 * 2. **un codice TOTP non si può riusare** entro i suoi 30 secondi di
 *    validità (`two_factor_last_window`). Senza, un codice intercettato
 *    resta valido fino alla scadenza.
 */
class TwoFactorService
{
    /** Quanti codici di recupero si generano. */
    public const RECOVERY_CODES = 8;

    public function __construct(
        private readonly Google2FA $google2fa,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Genera un segreto nuovo e lo salva NON confermato.
     *
     * Non confermato di proposito: finché l'utente non dimostra che l'app
     * produce codici validi, il 2FA non è attivo. Un utente che chiude la
     * pagina a metà configurazione non deve restare chiuso fuori al login
     * successivo.
     */
    public function startEnrollment(User $user): string
    {
        $secret = $this->google2fa->generateSecretKey(32);

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => null,
            'two_factor_last_window' => null,
            // I codici di recupero si generano solo alla conferma: generarli
            // adesso significherebbe mostrarli a chi poi non completa, e
            // averne in giro di validi per un 2FA che non esiste.
            'two_factor_recovery_codes' => null,
        ])->save();

        return $secret;
    }

    /**
     * Conferma l'attivazione e restituisce i codici di recupero.
     *
     * I codici tornano **in chiaro una volta sola**: a database vanno
     * hashati. Chi non li salva ora li rigenera, e i vecchi muoiono.
     *
     * @return array<int, string>
     */
    public function confirm(User $user, string $code): array
    {
        if ($this->readSecret($user) === null) {
            throw new RuntimeException('Nessuna configurazione in corso: ricomincia.');
        }

        if (! $this->verifyTotp($user, $code)) {
            throw new RuntimeException(
                'Il codice non è valido. Controlla che l\'orologio del telefono sia corretto.'
            );
        }

        $plain = $this->generateRecoveryCodes();

        $user->forceFill([
            'two_factor_confirmed_at' => Carbon::now(),
            'two_factor_recovery_codes' => array_map(
                fn (string $codice): string => Hash::make($codice),
                $plain
            ),
        ])->save();

        $this->audit->log(
            action: AuditAction::TwoFactorEnabled,
            subject: $user,
            meta: ['email' => $user->email],
            actor: $user,
        );

        return $plain;
    }

    /**
     * Verifica un codice al login: prima il TOTP, poi i codici di recupero.
     *
     * In quest'ordine perché il TOTP è il caso normale: provare prima gli
     * otto hash dei codici di recupero costerebbe otto verifiche bcrypt a
     * ogni accesso.
     */
    public function verify(User $user, string $code): bool
    {
        $code = trim($code);

        if ($code === '') {
            return false;
        }

        if ($this->verifyTotp($user, $code)) {
            return true;
        }

        return $this->consumeRecoveryCode($user, $code);
    }

    /**
     * Verifica un codice TOTP, rifiutando il riuso.
     *
     * `verifyKeyNewer` restituisce la finestra temporale del codice accettato
     * e la confronta con l'ultima usata: lo stesso codice non passa due
     * volte, nemmeno entro i suoi 30 secondi.
     */
    private function verifyTotp(User $user, string $code): bool
    {
        $secret = $this->readSecret($user);

        if ($secret === null) {
            return false;
        }

        // Solo cifre: un codice con altri caratteri è un codice di recupero,
        // e passarlo alla libreria produrrebbe un'eccezione.
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }

        try {
            $window = $this->google2fa->verifyKeyNewer(
                $secret,
                $code,
                $user->two_factor_last_window === null
                    ? null
                    : (int) $user->two_factor_last_window
            );
        } catch (\Throwable) {
            return false;
        }

        if ($window === false) {
            return false;
        }

        $user->forceFill(['two_factor_last_window' => $window])->save();

        return true;
    }

    /**
     * Legge il segreto, o null se non si decifra.
     *
     * La lettura stessa puo' sollevare: il cast `encrypted` decifra con la
     * APP_KEY, e dopo una rotazione della chiave il valore in tabella non e'
     * piu' leggibile. Sollevare al login darebbe un 500 sulla pagina del
     * codice, cioe' un utente chiuso fuori senza nessun messaggio; cosi'
     * invece vede «codice non valido» e un admin puo' sbloccarlo.
     *
     * Lo stesso vale per un valore scritto a mano in tabella.
     */
    private function readSecret(User $user): ?string
    {
        /*
         * Si decifra ESPLICITAMENTE il valore in tabella invece di affidarsi
         * al cast: cosi' il caso «non si decifra» e' visibile nel codice, e
         * non e' un'eccezione che affiora da un accesso a proprieta'.
         */
        $raw = $user->getAttributes()['two_factor_secret'] ?? null;

        if (blank($raw)) {
            return null;
        }

        try {
            $secret = Crypt::decryptString((string) $raw);
        } catch (DecryptException) {
            // Capita dopo una rotazione della APP_KEY: il segreto non e' piu'
            // leggibile. Si rifiuta il codice, e un admin sblocca l'utente.
            return null;
        }

        return blank($secret) ? null : $secret;
    }

    /**
     * Consuma un codice di recupero.
     *
     * Monouso: una volta usato viene rimosso. Un codice di recupero riusabile
     * è una password permanente scritta su un foglio.
     */
    private function consumeRecoveryCode(User $user, string $code): bool
    {
        $codes = $user->two_factor_recovery_codes;

        if (! is_array($codes) || $codes === []) {
            return false;
        }

        $normalised = $this->normaliseRecoveryCode($code);

        foreach ($codes as $index => $hash) {
            if (! Hash::check($normalised, (string) $hash)) {
                continue;
            }

            unset($codes[$index]);

            $user->forceFill([
                'two_factor_recovery_codes' => array_values($codes),
            ])->save();

            $this->audit->log(
                action: AuditAction::TwoFactorRecoveryUsed,
                subject: $user,
                meta: [
                    'email' => $user->email,
                    // Quanti ne restano: se arrivano a zero e il telefono è
                    // perso, l'unica via è lo sblocco da parte dell'admin.
                    'codici_rimasti' => count($codes),
                ],
                actor: $user,
            );

            return true;
        }

        return false;
    }

    /**
     * Rigenera i codici di recupero, invalidando i precedenti.
     *
     * @return array<int, string>
     */
    public function regenerateRecoveryCodes(User $user): array
    {
        if (! $user->hasTwoFactorEnabled()) {
            throw new RuntimeException('Il secondo fattore non è attivo.');
        }

        $plain = $this->generateRecoveryCodes();

        $user->forceFill([
            'two_factor_recovery_codes' => array_map(
                fn (string $codice): string => Hash::make($codice),
                $plain
            ),
        ])->save();

        return $plain;
    }

    /**
     * Disattiva il secondo fattore.
     *
     * `$actor` è chi esegue l'operazione, che può essere diverso da `$user`:
     * un admin che sblocca un collega. La distinzione finisce nel registro
     * azioni, ed è il dato che conta — uno sblocco fatto da qualcun altro è
     * esattamente ciò che si vuole poter ricostruire.
     */
    public function disable(User $user, ?User $actor = null): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_window' => null,
        ])->save();

        $this->audit->log(
            action: AuditAction::TwoFactorDisabled,
            subject: $user,
            meta: [
                'email' => $user->email,
                'da_se_stesso' => $actor !== null && $actor->id === $user->id,
                // null = da riga di comando. Attribuirlo all'utente stesso
                // falserebbe il registro proprio sull'informazione che conta:
                // chi ha abbassato la difesa.
                'da_riga_di_comando' => $actor === null,
            ],
            actor: $actor,
        );
    }

    /**
     * L'URI per il QR code.
     *
     * L'emittente è il nome del prodotto: nell'app di autenticazione l'utente
     * vedrà «FIANCA Growth (mario@studio.it)», che è quello che serve a
     * distinguerlo dagli altri dieci codici che ha.
     */
    public function provisioningUri(User $user): string
    {
        $secret = $this->readSecret($user);

        if ($secret === null) {
            throw new RuntimeException('Nessuna configurazione in corso.');
        }

        return $this->google2fa->getQRCodeUrl(
            (string) config('fianca.product.name', 'FIANCA Growth'),
            (string) $user->email,
            $secret
        );
    }

    /**
     * Il QR come SVG inline.
     *
     * Generato sul server e non con un servizio esterno: mandare il segreto
     * TOTP all'API di qualcun altro per farsi disegnare un quadrato
     * vanificherebbe l'intera misura.
     */
    public function qrCodeSvg(User $user, int $size = 220): string
    {
        $writer = new Writer(new ImageRenderer(
            new RendererStyle($size, 0),
            new SvgImageBackEnd
        ));

        return $writer->writeString($this->provisioningUri($user));
    }

    /**
     * Il segreto in gruppi di quattro, per chi non può inquadrare il QR.
     */
    public function formattedSecret(User $user): string
    {
        return trim(chunk_split((string) $user->two_factor_secret, 4, ' '));
    }

    /**
     * Genera codici di recupero leggibili.
     *
     * Formato `XXXX-XXXX`, maiuscole e cifre senza caratteri ambigui: questi
     * codici si trascrivono a mano da un foglio, e `0`/`O` o `1`/`l`
     * produrrebbero errori di battitura proprio nel momento in cui non si ha
     * accesso a nient'altro.
     *
     * @return array<int, string>
     */
    private function generateRecoveryCodes(): array
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $codes = [];

        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $parts = [];

            for ($p = 0; $p < 2; $p++) {
                $part = '';

                for ($c = 0; $c < 4; $c++) {
                    $part .= $alphabet[random_int(0, strlen($alphabet) - 1)];
                }

                $parts[] = $part;
            }

            $codes[] = implode('-', $parts);
        }

        return $codes;
    }

    /**
     * Normalizza un codice di recupero digitato a mano.
     *
     * Maiuscole e trattino ripristinato: chi lo trascrive lo scrive in
     * minuscolo, con spazi, o senza trattino, e rifiutarlo per questo sarebbe
     * crudele in un momento in cui è l'unica via d'accesso.
     */
    private function normaliseRecoveryCode(string $code): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? $code);

        return strlen($clean) === 8
            ? substr($clean, 0, 4).'-'.substr($clean, 4)
            : $clean;
    }

    /**
     * Quanti codici di recupero restano.
     */
    public function remainingRecoveryCodes(User $user): int
    {
        return is_array($user->two_factor_recovery_codes)
            ? count($user->two_factor_recovery_codes)
            : 0;
    }

    /**
     * Gli utenti per cui il secondo fattore è obbligatorio ma non attivo.
     *
     * Serve al pannello utenti: un elenco di chi deve ancora configurarlo è
     * l'unico modo di accorgersene senza chiedere a ognuno.
     *
     * @return Collection<int, User>
     */
    public function pendingEnrollment()
    {
        return User::query()
            ->whereIn('role', array_map(
                fn ($role): string => $role->value,
                UserRole::requiringTwoFactor()
            ))
            ->whereNull('two_factor_confirmed_at')
            ->orderBy('name')
            ->get();
    }
}
