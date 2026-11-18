<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `users.google_workspace_token` da `json` a `text`.
 *
 * La colonna era dichiarata `json`, ma il cast del modello è
 * `encrypted:array`: dentro non c'è un oggetto JSON, c'è una **stringa
 * cifrata**. Dichiararla `json` afferma una struttura che il contenuto non
 * ha.
 *
 * SQLite non verifica niente, quindi funzionava. MariaDB implementa `JSON`
 * come `LONGTEXT` più un vincolo `CHECK (json_valid(colonna))`: al primo
 * salvataggio del token rifiuta con «CONSTRAINT `users.google_workspace_token`
 * failed». Si sarebbe visto al primo collegamento a Google Workspace in
 * produzione — cioè su un'azione che l'utente fa una volta e che, fallendo,
 * sembra un problema di Google.
 *
 * Il vincolo va rimosso **esplicitamente**: cambiare il tipo della colonna non
 * porta via il `CHECK`, che per MariaDB è un oggetto a sé con un nome proprio.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->dropJsonCheck();

        Schema::table('users', function (Blueprint $table): void {
            $table->text('google_workspace_token')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->json('google_workspace_token')->nullable()->change();
        });
    }

    /**
     * Rimuove il vincolo `json_valid` che MariaDB crea da sé.
     *
     * `IF EXISTS` perché la stessa migrazione deve passare su un database
     * creato dopo questa correzione, dove il vincolo non c'è mai stato.
     */
    private function dropJsonCheck(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::statement('ALTER TABLE `users` DROP CONSTRAINT IF EXISTS `google_workspace_token`');
    }
};
