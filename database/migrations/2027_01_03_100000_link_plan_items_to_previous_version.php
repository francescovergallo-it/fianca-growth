<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Da quale voce del piano precedente viene: serve a mostrare le differenze. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('investment_plan_items', function (Blueprint $table): void {
            $table->foreignId('previous_item_id')->nullable()
                ->constrained('investment_plan_items', indexName: 'plan_items_previous_fk')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('investment_plan_items', function (Blueprint $table): void {
            $table->dropForeign('plan_items_previous_fk');
            $table->dropColumn('previous_item_id');
        });
    }
};
