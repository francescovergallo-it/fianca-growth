<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('action_plans', function (Blueprint $table) {
            $table->foreignId('parent_action_plan_id')
                ->nullable()
                ->after('project_id')
                ->constrained('action_plans')
                ->nullOnDelete();
            $table->foreignId('source_contract_upload_id')
                ->nullable()
                ->after('parent_action_plan_id')
                ->constrained('project_contract_uploads')
                ->nullOnDelete();
            $table->text('expected_output')->nullable()->after('description');
            $table->decimal('planned_days', 6, 2)->nullable()->after('expected_output');
            $table->text('contractual_scope')->nullable()->after('planned_days');
            $table->string('contractual_quote_item')->nullable()->after('contractual_scope');
            $table->boolean('is_generated_from_contract')->default(false)->after('contractual_quote_item');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('action_plans', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_action_plan_id');
            $table->dropConstrainedForeignId('source_contract_upload_id');
            $table->dropColumn([
                'expected_output',
                'planned_days',
                'contractual_scope',
                'contractual_quote_item',
                'is_generated_from_contract',
            ]);
        });
    }
};
