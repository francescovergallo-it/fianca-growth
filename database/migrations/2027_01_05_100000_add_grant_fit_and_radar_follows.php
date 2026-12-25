<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bandi seguiti, contributo per progetto, cumulabilità con fonte, preferenza
 * sugli avvisi dei bandi. Solo aggiunte: nessun dato esistente cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Il radar è comune a tutti gli studi, la scelta di seguire no.
        Schema::create('radar_follows', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');
            $table->foreignId('radar_item_id')->constrained('radar_items')->cascadeOnDelete();
            $table->string('stage', 30);
            $table->text('note')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'radar_item_id']);
            $table->index(['tenant_id', 'stage']);
        });

        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->decimal('min_aid_amount', 15, 2)->nullable();
            // Una stima dello studio, non un dato del bando.
            $table->decimal('expected_aid_amount', 15, 2)->nullable();
            $table->string('cumulation_source', 500)->nullable();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('grant_notices_enabled')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('grant_notices_enabled'));
        Schema::table('grant_programs', fn (Blueprint $table) => $table->dropColumn(['min_aid_amount', 'expected_aid_amount', 'cumulation_source']));
        Schema::dropIfExists('radar_follows');
    }
};
