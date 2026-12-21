<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\HubSessionController;
use App\Http\Controllers\Auth\InvitationAcceptanceController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\VerifyEmailController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Due porte — e una terza, stretta, per i soli clienti
|--------------------------------------------------------------------------
|
| Con `fianca.hub.accesso` acceso l'identità dello STAFF sta nell'hub FIANCA:
| login, password e secondo fattore dello staff passano da lì, e qui non si
| registra nessuna rotta che tocchi la password dello staff (registrazione,
| password dimenticata, reimpostazione). Una seconda strada verso la stessa
| password sarebbe la prima cosa a divergere.
|
| I CLIENTI FINALI non fanno parte dell'organizzazione e non stanno sull'hub:
| vivono dentro Growth. Per loro resta aperta una porta locale — accettazione
| dell'invito (dove scelgono la password), accesso con quella password,
| cambio password — ristretta al confine `User::isLocalClient()`, che i
| controller e i middleware verificano a ogni passaggio. Niente reset via
| broker con l'hub acceso: chi dimentica la password si fa rimandare l'invito
| dallo studio (superficie in meno, e il broker tratterebbe anche lo staff).
|
| Hub spento: si entra come prima con la password locale, per tutti.
|
*/
$hub = (bool) config('fianca.hub.accesso');

Route::middleware('guest')->group(function () use ($hub) {
    Route::get('login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');

    if ($hub) {
        // Un solo POST /login: lo smistamento fra cliente locale (password
        // locale) e staff (hub) avviene dentro HubSessionController, senza
        // ripieghi fra le due vie.
        Route::post('login', [HubSessionController::class, 'store']);
        Route::get('accesso/codice', [HubSessionController::class, 'totp'])
            ->name('hub.totp');
        Route::post('accesso/codice', [HubSessionController::class, 'verifyTotp'])
            ->middleware('throttle:10,5')
            ->name('hub.totp.verify');
    } else {
        Route::post('login', [AuthenticatedSessionController::class, 'store']);

        /*
        |------------------------------------------------------------------
        | Registrazione pubblica
        |------------------------------------------------------------------
        |
        | Disattivata per default (config/fianca.php): le rotte non vengono
        | nemmeno registrate, quindi /register risponde 404. Gli utenti si
        | creano dal pannello admin (staff) o tramite invito firmato.
        |
        */
        if (config('fianca.registration_enabled')) {
            Route::get('register', [RegisteredUserController::class, 'create'])
                ->name('register');

            Route::post('register', [RegisteredUserController::class, 'store']);
        }

        // Reset password locale: solo con l'hub spento. Con l'hub acceso lo
        // staff la rimette sull'hub, e aprirla qui la esporrebbe anche a lui.
        Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])
            ->name('password.request');

        Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
            ->name('password.email');

        Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])
            ->name('password.reset');

        Route::post('reset-password', [NewPasswordController::class, 'store'])
            ->name('password.store');
    }

    /*
    |----------------------------------------------------------------------
    | Accettazione invito — porta d'ingresso dei clienti locali
    |----------------------------------------------------------------------
    |
    | Disponibile anche con l'hub acceso: è qui che il cliente finale sceglie
    | la sua password. Con hub spento vale anche per lo staff invitato. Il
    | controller rifiuta un invito che, con l'hub acceso, non sia per un
    | cliente. GET e POST condividono la stessa URI firmata, così il form può
    | rimandare alla stessa URL completa di firma e token.
    |
    */
    Route::middleware('signed')->group(function () {
        Route::get('inviti/{invitation}/accetta', [InvitationAcceptanceController::class, 'create'])
            ->name('invitations.accept');

        Route::post('inviti/{invitation}/accetta', [InvitationAcceptanceController::class, 'store'])
            ->name('invitations.accept.store');
    });
});

Route::middleware('auth')->group(function () use ($hub) {
    Route::get('verify-email', EmailVerificationPromptController::class)
        ->name('verification.notice');

    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    if ($hub) {
        // La stessa uscita per tutti (per un cliente locale `esci()` senza
        // gettone è un no-op).
        Route::post('logout', [HubSessionController::class, 'destroy'])
            ->name('logout');

        // Cambio password obbligatorio: con l'hub acceso riguarda i soli
        // clienti locali (ForcePasswordChange ignora lo staff). La pagina e il
        // controller valgono anche per loro.
        Route::get('cambia-password', [PasswordController::class, 'change'])->name('password.change');
        Route::put('password', [PasswordController::class, 'update'])->name('password.update');

        return;
    }

    Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])
        ->name('password.confirm');

    Route::post('confirm-password', [ConfirmablePasswordController::class, 'store']);

    // Cambio password obbligatorio al primo accesso.
    Route::get('cambia-password', [PasswordController::class, 'change'])->name('password.change');

    Route::put('password', [PasswordController::class, 'update'])->name('password.update');

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');
});
