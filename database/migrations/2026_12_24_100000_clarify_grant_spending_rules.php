<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Regole di spesa e rendicontazione dette per esteso.
 *
 * Solo aggiunte: nessuna regola esistente viene convertita. Quelle ambigue le
 * segnala la pagina del bando, e le sistema una persona.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_expense_categories', function (Blueprint $table): void {
            $table->decimal('min_amount', 15, 2)->nullable()->after('max_share_percent');
        });

        Schema::table('grant_rules', function (Blueprint $table): void {
            $table->string('source', 500)->nullable()->after('message');
            $table->text('note')->nullable()->after('source');
        });

        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->decimal('max_aid_amount', 15, 2)->nullable();
            $table->boolean('requires_cup_in_invoice')->nullable();
            $table->string('sworn_appraisal', 20)->nullable();
            $table->text('sworn_appraisal_condition')->nullable();
            $table->string('supplier_release_url', 500)->nullable();
            $table->string('supplier_release_file_path')->nullable();
            $table->string('supplier_release_file_name')->nullable();
            // Fonte nel bando e nota di ogni regola di rendicontazione.
            $table->json('reporting_sources')->nullable();
        });

        Schema::create('grant_rule_overrides', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->default('default')->index();
            $table->foreignId('grant_application_id')->constrained('grant_applications')->cascadeOnDelete();
            $table->foreignId('grant_rule_id')->nullable()->constrained('grant_rules')->nullOnDelete();
            // L'impronta della regola: se il bando la cambia, il superamento decade.
            $table->string('rule_fingerprint', 64);
            $table->text('violation');
            $table->text('reason');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grant_rule_overrides');

        Schema::table('grant_programs', fn (Blueprint $table) => $table->dropColumn([
            'max_aid_amount', 'requires_cup_in_invoice', 'sworn_appraisal', 'sworn_appraisal_condition',
            'supplier_release_url', 'supplier_release_file_path', 'supplier_release_file_name', 'reporting_sources',
        ]));
        Schema::table('grant_rules', fn (Blueprint $table) => $table->dropColumn(['source', 'note']));
        Schema::table('grant_expense_categories', fn (Blueprint $table) => $table->dropColumn('min_amount'));
    }
};
