<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Validità dei documenti per studio e per bando; scadenza, CUP e CIG in fattura.
 *
 * Solo aggiunte: i documenti e le spese già scritti restano come sono.
 */
return new class extends Migration
{
    public function up(): void
    {
        // I tipi di documento sono comuni a tutti gli studi: la validità scelta da uno sta qui.
        Schema::create('document_type_validities', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->default('default');
            $table->foreignId('document_type_id')->constrained('document_types')->cascadeOnDelete();

            // Nullo = per questo studio non scade.
            $table->unsignedSmallInteger('validity_days')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'document_type_id']);
        });

        Schema::table('grant_document_requirements', function (Blueprint $table): void {
            // Il bando può volere un documento più recente di quanto basti di solito.
            $table->unsignedSmallInteger('max_age_days')->nullable();
        });

        Schema::table('expenses', function (Blueprint $table): void {
            $table->date('due_date')->nullable();
            $table->string('cup')->nullable();
            $table->string('cig')->nullable();
            $table->timestamp('codes_notified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropColumn(['due_date', 'cup', 'cig', 'codes_notified_at']);
        });

        Schema::table('grant_document_requirements', function (Blueprint $table): void {
            $table->dropColumn('max_age_days');
        });

        Schema::dropIfExists('document_type_validities');
    }
};
