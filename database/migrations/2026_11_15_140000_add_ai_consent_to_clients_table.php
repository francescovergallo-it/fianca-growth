<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Consenso del cliente al trattamento tramite AI.
 *
 * Serve per i casi in cui non è possibile mascherare: documenti interi
 * (visure, bilanci, fatture in PDF) che vengono inviati al provider così
 * come sono. I prompt testuali passano comunque dalla mascheratura.
 *
 * Si registra anche quando e da chi è stato raccolto: senza queste due
 * informazioni il consenso non è dimostrabile.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->boolean('ai_processing_consent')->default(false)->after('notes');
            $table->timestamp('ai_processing_consent_at')->nullable()->after('ai_processing_consent');
            $table->foreignId('ai_processing_consent_by')
                ->nullable()
                ->after('ai_processing_consent_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->string('ai_processing_consent_note', 500)->nullable()->after('ai_processing_consent_by');
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ai_processing_consent_by');
            $table->dropColumn([
                'ai_processing_consent',
                'ai_processing_consent_at',
                'ai_processing_consent_note',
            ]);
        });
    }
};
