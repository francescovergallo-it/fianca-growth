<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Preferenza sul riepilogo email.
 *
 * Una colonna booleana e non una tabella di preferenze per tipo di evento: la
 * scelta del committente è che le notifiche vivano nella piattaforma e che
 * l'email sia **un solo riepilogo al giorno**. Con un canale solo, la
 * preferenza è una: lo voglio o non lo voglio.
 *
 * Default `true`. Un cliente che non riceve nulla non torna sulla
 * piattaforma, e la notifica in-app che nessuno guarda non è una notifica.
 * Disattivarlo è un gesto esplicito dell'utente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('email_digest_enabled')->default(true)->after('client_sub_role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('email_digest_enabled');
        });
    }
};
