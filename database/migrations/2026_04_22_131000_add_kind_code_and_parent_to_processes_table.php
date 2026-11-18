<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('processes', function (Blueprint $table) {
            $table->enum('kind', ['process', 'procedure'])->default('process')->after('client_operator_id');
            $table->string('code', 50)->nullable()->after('kind');
            $table->foreignId('parent_process_id')->nullable()->after('code')->constrained('processes')->nullOnDelete();
            $table->unique(['project_id', 'code']);
        });
    }

    public function down(): void
    {
        /*
         * L'indice unico (project_id, code) è anche quello che soddisfa la
         * chiave esterna su `project_id`.
         *
         * Su MySQL e MariaDB una chiave esterna pretende un indice sulla
         * propria colonna, e qui non ce n'è un altro: eliminare l'unico senza
         * prima liberare il vincolo fa rifiutare il rollback con «Cannot drop
         * index: needed in a foreign key constraint». SQLite non ha quel
         * legame, quindi l'ordine sbagliato funzionava in sviluppo.
         *
         * Il vincolo si rimuove e si rimette con lo stesso `cascadeOnDelete`
         * dell'originale, invece di lasciare dietro un indice di servizio: la
         * tabella torna esattamente nella forma che aveva prima.
         */
        Schema::table('processes', function (Blueprint $table) {
            $table->dropForeign(['project_id']);
        });

        Schema::table('processes', function (Blueprint $table) {
            $table->dropUnique('processes_project_id_code_unique');
        });

        Schema::table('processes', function (Blueprint $table) {
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
        });

        Schema::table('processes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_process_id');
            $table->dropColumn(['kind', 'code']);
        });
    }
};
