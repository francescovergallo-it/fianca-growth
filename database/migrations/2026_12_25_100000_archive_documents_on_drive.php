<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cartelle distinte per studio e registro delle copie su Drive.
 *
 * Il vincolo si allarga allo studio: nessuna riga cambia. Quello nuovo nasce
 * prima di togliere il vecchio, così la tabella non resta mai senza.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drive_folders', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'owner_type', 'owner_id', 'node'], 'drive_folders_tenant_owner_node_unique');
        });
        Schema::table('drive_folders', function (Blueprint $table): void {
            $table->dropUnique('drive_folders_owner_node_unique');
        });

        Schema::create('drive_copies', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->index();

            // Un documento del cliente oppure una spesa con la sua fattura.
            $table->string('source_type');
            $table->unsignedBigInteger('source_id');

            $table->string('status', 20);
            $table->text('error')->nullable();
            $table->string('drive_file_id', 128)->nullable();
            $table->timestamp('copied_at')->nullable();
            $table->timestamps();

            $table->unique(['source_type', 'source_id'], 'drive_copies_source_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drive_copies');

        // Se due studi hanno già le proprie cartelle il vecchio vincolo non può
        // tornare, e il database lo rifiuta: meglio che perdere i riferimenti.
        Schema::table('drive_folders', function (Blueprint $table): void {
            $table->unique(['owner_type', 'owner_id', 'node'], 'drive_folders_owner_node_unique');
        });
        Schema::table('drive_folders', function (Blueprint $table): void {
            $table->dropUnique('drive_folders_tenant_owner_node_unique');
        });
    }
};
