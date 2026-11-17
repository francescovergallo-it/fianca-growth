<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Autenticazione a due fattori (TOTP).
 *
 * Tre colonne, e ognuna ha una scelta dentro.
 *
 * **`two_factor_secret` cifrata.** È il seme con cui si generano i codici:
 * chi la legge può produrre codici validi per sempre. Cifrata con la
 * `APP_KEY`, quindi un dump del database rubato senza il file `.env` non
 * basta. Conseguenza da ricordare: ruotare la `APP_KEY` rende illeggibili i
 * segreti e costringe tutti a riconfigurare il 2FA.
 *
 * **`two_factor_confirmed_at`** distingue «ho generato un segreto» da «ho
 * dimostrato che l'app funziona». Senza questa distinzione, un utente che
 * chiude la pagina a metà configurazione resterebbe con il 2FA attivo e
 * un'app che non ha mai inquadrato il QR: chiuso fuori al login successivo.
 *
 * **`two_factor_recovery_codes` con codici HASHATI**, non cifrati. Un codice
 * di recupero vale una password: se il database viene letto, dei codici
 * cifrati con una chiave che sta sullo stesso server sono utilizzabili.
 * Hashati non si possono ri-mostrare, e questo è voluto: si vedono una volta
 * sola, alla generazione. Chi li perde li rigenera, e i vecchi muoiono.
 *
 * **`two_factor_last_window`** è la finestra temporale dell'ultimo codice
 * accettato. Serve a rifiutare il riuso dello stesso codice entro i suoi 30
 * secondi di validità: senza, un codice intercettato resta utilizzabile fino
 * alla scadenza.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('two_factor_secret')->nullable()->after('password');
            $table->text('two_factor_recovery_codes')->nullable()->after('two_factor_secret');
            $table->timestamp('two_factor_confirmed_at')->nullable()->after('two_factor_recovery_codes');
            $table->unsignedBigInteger('two_factor_last_window')->nullable()->after('two_factor_confirmed_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn([
                'two_factor_secret',
                'two_factor_recovery_codes',
                'two_factor_confirmed_at',
                'two_factor_last_window',
            ]);
        });
    }
};
