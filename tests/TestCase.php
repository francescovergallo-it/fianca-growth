<?php

namespace Tests;

use App\Http\Middleware\EnsureTwoFactor;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Carbon;

abstract class TestCase extends BaseTestCase
{
    /**
     * Nei test un utente dello staff si assume già passato dall'onboarding.
     *
     * Il secondo fattore è obbligatorio per admin ed editor: senza questa
     * assunzione, ogni test che agisce come editor verrebbe dirottato sulla
     * pagina di configurazione, e centosettanta test asserirebbero un
     * redirect invece della cosa che vogliono verificare.
     *
     * L'assunzione è esplicita e si può togliere: `TwoFactorTest` la
     * disattiva, perché quello è il test che verifica proprio il percorso di
     * configurazione e verifica.
     */
    protected bool $assumeTwoFactorCompleted = true;

    /**
     * Mettere un bando in catalogo fa partire scaricamento e lettura: nei test
     * la coda è immediata, e ogni bando di prova uscirebbe su Internet. Chi
     * prova la lettura la riaccende, con le risposte simulate.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['fianca.grant_reading.enabled' => false]);
    }

    /**
     * Autentica un utente, completando il secondo fattore se serve.
     *
     * L'override sta qui e non in un trait da ricordarsi di usare: un test
     * nuovo che agisce come editor deve funzionare senza che chi lo scrive
     * sappia che esiste un 2FA obbligatorio.
     */
    public function actingAs(Authenticatable $user, $guard = null): static
    {
        parent::actingAs($user, $guard);

        if ($this->assumeTwoFactorCompleted && $user instanceof User) {
            $this->completeTwoFactor($user);
        }

        return $this;
    }

    /**
     * Segna il secondo fattore come configurato e verificato.
     *
     * Due cose distinte, e servono entrambe:
     *
     * - chi lo ha **obbligatorio** e non lo ha configurato viene dirottato
     *   sulla pagina di configurazione: si scrive un segreto confermato;
     * - chi lo ha configurato deve averlo **verificato in questa sessione**:
     *   si mette la chiave di sessione.
     */
    protected function completeTwoFactor(User $user): void
    {
        if ($user->needsTwoFactorEnrollment()) {
            $user->forceFill([
                'two_factor_secret' => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567',
                'two_factor_recovery_codes' => [],
                'two_factor_confirmed_at' => Carbon::now(),
            ])->save();
        }

        if ($user->hasTwoFactorEnabled()) {
            $this->withSession([
                EnsureTwoFactor::SESSION_KEY => Carbon::now()->toDateTimeString(),
            ]);
        }
    }
}
