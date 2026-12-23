<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tipo di scadenza, stato scritto a mano, storico, avvisi sul bando.
 *
 * Solo aggiunte: i bandi esistenti restano come sono. Senza un tipo scritto
 * vale quello che dice la data: c'è, è certa; non c'è, è da verificare.
 *
 * `alerts.client_id` diventa facoltativo: «manca la scadenza di questo bando»
 * riguarda lo studio, non un'azienda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->string('deadline_type', 30)->nullable()->after('window_closes_at')->index();
            $table->string('window_closes_time', 5)->nullable()->after('deadline_type');
            $table->boolean('status_locked')->default(false)->after('status');
            $table->string('window_source', 2048)->nullable()->after('status_locked');
            $table->text('window_note')->nullable()->after('window_source');
        });

        Schema::create('grant_program_changes', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->default('default')->index();
            $table->foreignId('grant_program_id')->constrained('grant_programs')->cascadeOnDelete();
            $table->string('field', 30);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->string('source', 2048)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('radar_items', function (Blueprint $table): void {
            $table->string('deadline_type', 30)->nullable()->after('deadline_on');
        });

        Schema::table('alerts', function (Blueprint $table): void {
            $table->unsignedBigInteger('client_id')->nullable()->change();
            $table->foreignId('grant_program_id')->nullable()->after('grant_application_id')
                ->constrained('grant_programs')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        // Senza cliente la tabella di prima non li accetta; il ricalcolo
        // giornaliero li ricrea se si torna avanti.
        DB::table('alerts')->whereNull('client_id')->delete();

        Schema::table('alerts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('grant_program_id');
        });
        Schema::table('alerts', function (Blueprint $table): void {
            $table->unsignedBigInteger('client_id')->nullable(false)->change();
        });

        Schema::table('radar_items', fn (Blueprint $table) => $table->dropColumn('deadline_type'));

        Schema::dropIfExists('grant_program_changes');

        Schema::table('grant_programs', fn (Blueprint $table) => $table->dropIndex(['deadline_type']));
        Schema::table('grant_programs', fn (Blueprint $table) => $table->dropColumn([
            'deadline_type', 'window_closes_time', 'status_locked', 'window_source', 'window_note',
        ]));
    }
};
