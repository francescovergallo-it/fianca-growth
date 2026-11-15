<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->string('company_name');
            $table->string('vat_number', 20)->nullable();
            $table->string('fiscal_code', 20)->nullable();
            $table->string('sector', 100)->nullable();
            $table->enum('company_size', ['micro', 'piccola', 'media', 'startup']);
            $table->string('legal_form', 50)->nullable();
            $table->text('address')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('province', 5)->nullable();
            $table->boolean('is_multi_site')->default(false);
            $table->unsignedInteger('sites_count')->default(1);
            $table->string('contact_name')->nullable();
            $table->string('contact_email')->nullable();
            $table->string('contact_phone', 50)->nullable();
            $table->text('notes')->nullable();
            $table->string('google_drive_folder_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('client_sites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->text('address')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('province', 5)->nullable();
            $table->boolean('is_headquarters')->default(false);
            $table->unsignedInteger('employees_count')->nullable();
            $table->text('services_offered')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_project_id')->nullable()->constrained('projects')->nullOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->enum('current_phase', ['ascolto', 'analisi', 'azioni', 'assistenza'])->default('ascolto');
            $table->enum('status', ['draft', 'active', 'paused', 'completed', 'archived'])->default('draft');
            $table->date('start_date')->nullable();
            $table->date('expected_end_date')->nullable();
            $table->date('actual_end_date')->nullable();
            $table->string('google_drive_folder_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('survey_areas', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('survey_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('area_id')->constrained('survey_areas')->restrictOnDelete();
            $table->string('code', 50)->nullable()->unique();
            $table->text('question_text');
            $table->enum('question_type', ['single_choice', 'multiple_choice', 'scale_1_5', 'text', 'yes_no_partial']);
            $table->json('options')->nullable();
            $table->string('normative_ref')->nullable();
            $table->text('help_text')->nullable();
            $table->boolean('is_critical')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('survey_responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained('survey_questions')->restrictOnDelete();
            $table->text('response_value')->nullable();
            $table->unsignedSmallInteger('response_score')->nullable();
            $table->text('consultant_notes')->nullable();
            $table->boolean('is_gap')->default(false);
            $table->enum('gap_severity', ['low', 'medium', 'high', 'critical'])->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'question_id']);
        });

        Schema::create('tech_census', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->enum('tool_category', ['crm', 'erp', 'marketing_automation', 'analytics', 'ai_tools', 'ads_platform', 'ecommerce', 'email_marketing', 'project_management', 'accounting', 'hr_system', 'other']);
            $table->string('tool_name')->nullable();
            $table->boolean('is_present')->default(false);
            $table->boolean('is_configured')->default(false);
            $table->boolean('is_actively_used')->default(false);
            $table->text('integration_with')->nullable();
            $table->text('gap_notes')->nullable();
            $table->text('recommendation')->nullable();
            $table->timestamps();
        });

        Schema::create('digital_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->enum('channel_type', ['website', 'seo', 'social_facebook', 'social_instagram', 'social_linkedin', 'social_tiktok', 'google_ads', 'meta_ads', 'linkedin_ads', 'email_newsletter', 'blog', 'youtube', 'other']);
            $table->boolean('is_active')->default(false);
            $table->boolean('has_analytics')->default(false);
            $table->boolean('has_strategy')->default(false);
            $table->decimal('monthly_budget', 10, 2)->nullable();
            $table->text('performance_notes')->nullable();
            $table->text('gap_notes')->nullable();
            $table->timestamps();
        });

        Schema::create('processes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->enum('area', ['direzione', 'commerciale', 'marketing', 'operativo', 'amministrazione', 'hr', 'qualita', 'it_sicurezza', 'logistica', 'other']);
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('owner_role')->nullable();
            $table->enum('has_written_procedure', ['yes', 'no', 'partial'])->default('no');
            $table->text('input_description')->nullable();
            $table->text('output_description')->nullable();
            $table->text('tools_used')->nullable();
            $table->text('criticalities')->nullable();
            $table->foreignId('site_id')->nullable()->constrained('client_sites')->nullOnDelete();
            $table->boolean('is_centralized')->default(true);
            $table->text('consultant_observations')->nullable();
            $table->timestamps();
        });

        Schema::create('normative_references', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->enum('category', ['legge_italiana', 'standard_iso', 'standard_uni', 'direttiva_eu', 'altro']);
            $table->json('applies_to_phases')->nullable();
            $table->json('applicable_sectors')->nullable();
            $table->json('applicable_sizes')->nullable();
            $table->boolean('is_mandatory')->default(false);
            $table->timestamps();
        });

        Schema::create('compliance_status', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('normative_id')->constrained('normative_references')->restrictOnDelete();
            $table->enum('status', ['compliant', 'partial', 'non_compliant', 'not_applicable', 'to_verify'])->default('to_verify');
            $table->text('evidence')->nullable();
            $table->text('gap_description')->nullable();
            $table->text('recommended_action')->nullable();
            $table->enum('priority', ['low', 'medium', 'high', 'critical'])->default('medium');
            $table->enum('phase_detected', ['ascolto', 'analisi', 'azioni', 'assistenza'])->default('ascolto');
            $table->timestamps();
            $table->unique(['project_id', 'normative_id']);
        });

        Schema::create('project_phases', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->enum('phase', ['ascolto', 'analisi', 'azioni', 'assistenza']);
            $table->enum('status', ['pending', 'in_progress', 'review', 'completed'])->default('pending');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->longText('ai_report_draft')->nullable();
            $table->longText('ai_report_reviewed')->nullable();
            $table->longText('ai_report_final')->nullable();
            $table->text('ai_prompt_used')->nullable();
            $table->string('ai_model_used', 50)->nullable();
            $table->string('google_drive_file_id')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'phase']);
        });

        Schema::create('action_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('responsible')->nullable();
            $table->foreignId('normative_ref_id')->nullable()->constrained('normative_references')->nullOnDelete();
            $table->enum('priority', ['low', 'medium', 'high', 'critical'])->default('medium');
            $table->enum('status', ['planned', 'in_progress', 'completed', 'cancelled'])->default('planned');
            $table->text('kpi_target')->nullable();
            $table->text('kpi_actual')->nullable();
            $table->date('due_date')->nullable();
            $table->date('completed_date')->nullable();
            $table->timestamps();
        });

        Schema::create('time_entries', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->enum('phase', ['ascolto', 'analisi', 'azioni', 'assistenza']);
            $table->date('activity_date');
            $table->decimal('hours', 4, 2);
            $table->text('description');
            $table->enum('activity_type', ['field_visit', 'analysis', 'report_writing', 'meeting', 'training', 'audit', 'other'])->default('other');
            $table->foreignId('site_id')->nullable()->constrained('client_sites')->nullOnDelete();
            $table->boolean('is_billable')->default(true);
            $table->timestamps();
        });

        Schema::create('ai_interactions', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 64)->index();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('interaction_type', ['report_generation', 'db_query', 'suggestion', 'text_review', 'custom']);
            $table->longText('prompt_sent');
            $table->longText('response_received')->nullable();
            $table->string('model_used', 50)->default('gemini-2.5-flash');
            $table->unsignedInteger('tokens_input')->nullable();
            $table->unsignedInteger('tokens_output')->nullable();
            $table->decimal('cost_estimated', 8, 4)->nullable();
            $table->enum('user_feedback', ['useful', 'not_useful', 'edited'])->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_interactions');
        Schema::dropIfExists('time_entries');
        Schema::dropIfExists('action_plans');
        Schema::dropIfExists('project_phases');
        Schema::dropIfExists('compliance_status');
        Schema::dropIfExists('normative_references');
        Schema::dropIfExists('processes');
        Schema::dropIfExists('digital_channels');
        Schema::dropIfExists('tech_census');
        Schema::dropIfExists('survey_responses');
        Schema::dropIfExists('survey_questions');
        Schema::dropIfExists('survey_areas');
        Schema::dropIfExists('projects');
        Schema::dropIfExists('client_sites');
        Schema::dropIfExists('clients');
    }
};
