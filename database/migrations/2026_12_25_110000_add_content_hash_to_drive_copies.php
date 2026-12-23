<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L'impronta del contenuto inviato al Drive.
 *
 * Serve a ritrovare la copia quando si elimina il documento, anche se l'invio
 * è arrivato in fondo senza che Growth abbia saputo l'id del file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drive_copies', function (Blueprint $table): void {
            $table->string('content_hash', 64)->nullable()->after('drive_file_id');
        });
    }

    public function down(): void
    {
        Schema::table('drive_copies', function (Blueprint $table): void {
            $table->dropColumn('content_hash');
        });
    }
};
