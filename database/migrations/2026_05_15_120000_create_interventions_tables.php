<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('interventions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence_number')->default(0);
            $table->string('process_codes', 255)->nullable();
            $table->unsignedTinyInteger('priority_level')->default(2);
            $table->string('functional_area', 150)->default('');
            $table->string('area_code', 10)->default('');
            $table->string('operator_name', 150)->nullable();
            $table->string('title', 200);
            $table->text('body');
            $table->string('rationale', 500)->nullable();
            $table->date('deadline_date')->nullable();
            $table->string('status', 20)->default('proposed');
            $table->boolean('priority_overridden')->default(false);
            $table->string('source', 10)->default('ai');
            $table->unsignedTinyInteger('ai_confidence')->nullable();
            $table->timestamp('ai_generated_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['project_id', 'priority_level']);
            $table->index(['project_id', 'area_code']);
            $table->index(['project_id', 'status']);
        });

        Schema::create('intervention_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('report_name', 200);
            $table->json('filter_areas')->nullable();
            $table->json('filter_levels')->nullable();
            $table->json('filter_status')->nullable();
            $table->string('client_name', 200);
            $table->string('report_period', 100)->nullable();
            $table->text('consultant_note')->nullable();
            $table->unsignedSmallInteger('intervention_count')->default(0);
            $table->string('pdf_path', 500)->nullable();
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intervention_reports');
        Schema::dropIfExists('interventions');
    }
};
