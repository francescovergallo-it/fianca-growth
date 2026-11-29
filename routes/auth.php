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
| Due porte, una sola aperta
|--------------------------------------------------------------------------
|
| Con `fianca.hub.accesso` acceso l'identità sta nell'hub FIANCA: login,
| password, secondo fattore e inviti passano da lì, e qui non si registra
| nessuna rotta che tocchi una password (registrazione, password
| dimenticata, reimpostazione, accettazione inviti, cambio password). Una
| seconda strada verso la stessa password sarebbe la prima cosa a divergere.
|
| Spento, si entra come prima con la password locale.
|
*/
$hub = (bool) config('fianca.hub.accesso');

Route::middleware('guest')->group(function () use ($hub) {
    Route::get('login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');

    if ($hub) {
        Route::post('login', [HubSessionController::class, 'store']);
        Route::get('accesso/codice', [HubSessionController::class, 'totp'])
            ->name('hub.totp');
        Route::post('accesso/codice', [HubSessionController::class, 'verifyTotp'])
            ->middleware('throttle:10,5')
            ->name('hub.totp.verify');

        return;
    }

    Route::post('login', [AuthenticatedSessionController::class, 'store']);

    /*
    |----------------------------------------------------------------------
    | Registrazione pubblica
    |----------------------------------------------------------------------
    |
    | Disattivata per default (config/fianca.php): le rotte non vengono
    | nemmeno registrate, quindi /register risponde 404. Gli utenti si
    | creano dal pannello admin (staff) o tramite invito firmato (clienti).
    |
    */
    if (config('fianca.registration_enabled')) {
        Route::get('register', [RegisteredUserController::class, 'create'])
            ->name('register');

        Route::post('register', [RegisteredUserController::class, 'store']);
    }

    /*
    |----------------------------------------------------------------------
    | Accettazione invito
    |----------------------------------------------------------------------
    |
    | GET e POST condividono la stessa URI: la firma generata per il link
    | vale per entrambi i verbi, quindi il form può rimandare alla stessa
    | URL completa di firma e token.
    |
    */
    Route::middleware('signed')->group(function () {
        Route::get('inviti/{invitation}/accetta', [InvitationAcceptanceController::class, 'create'])
            ->name('invitations.accept');

        Route::post('inviti/{invitation}/accetta', [InvitationAcceptanceController::class, 'store'])
            ->name('invitations.accept.store');
    });

    Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');

    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
        ->name('password.email');

    Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');

    Route::post('reset-password', [NewPasswordController::class, 'store'])
        ->name('password.store');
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
        Route::post('logout', [HubSessionController::class, 'destroy'])
            ->name('logout');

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
