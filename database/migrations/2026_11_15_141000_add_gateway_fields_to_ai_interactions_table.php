<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campi aggiunti da AiGateway.
 *
 * `prompt_sent` continua a contenere il prompt, ma d'ora in poi quello
 * GIÀ MASCHERATO: è quanto è davvero uscito dal server. `redaction_summary`
 * dice quante occorrenze sono state mascherate per categoria, senza
 * rivelare quali valori.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_interactions', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('project_id')->constrained()->nullOnDelete();
            $table->foreignId('client_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
            $table->string('provider', 30)->default('gemini_api')->after('model_used');
            $table->string('purpose', 60)->nullable()->after('provider');
            $table->boolean('was_redacted')->default(false)->after('purpose');
            $table->json('redaction_summary')->nullable()->after('was_redacted');
            $table->unsignedInteger('duration_ms')->nullable()->after('redaction_summary');
            $table->string('status', 20)->default('ok')->after('duration_ms');
            $table->text('error_message')->nullable()->after('status');

            $table->index('purpose');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::table('ai_interactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
            $table->dropConstrainedForeignId('client_id');
            $table->dropColumn([
                'provider',
                'purpose',
                'was_redacted',
                'redaction_summary',
                'duration_ms',
                'status',
                'error_message',
            ]);
        });
    }
};
