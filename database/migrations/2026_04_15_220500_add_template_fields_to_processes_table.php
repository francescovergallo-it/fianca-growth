<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('processes', function (Blueprint $table) {
            $table->string('operator_name')->nullable()->after('name');
            $table->string('functional_area')->nullable()->after('operator_name');
            $table->string('geographic_area')->nullable()->after('functional_area');
            $table->text('target_customers')->nullable()->after('geographic_area');
            $table->text('requests_summary')->nullable()->after('target_customers');
            $table->text('recurring_tasks')->nullable()->after('requests_summary');
            $table->text('trigger_event')->nullable()->after('recurring_tasks');
            $table->text('participants_by_step')->nullable()->after('trigger_event');
            $table->text('documents_modules')->nullable()->after('participants_by_step');
            $table->text('improvement_opportunities')->nullable()->after('documents_modules');
        });
    }

    public function down(): void
    {
        Schema::table('processes', function (Blueprint $table) {
            $table->dropColumn([
                'operator_name',
                'functional_area',
                'geographic_area',
                'target_customers',
                'requests_summary',
                'recurring_tasks',
                'trigger_event',
                'participants_by_step',
                'documents_modules',
                'improvement_opportunities',
            ]);
        });
    }
};

