<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->decimal('total_investment_amount', 12, 2)->nullable()->after('description');
            $table->decimal('intervention_amount', 12, 2)->nullable()->after('total_investment_amount');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn([
                'total_investment_amount',
                'intervention_amount',
            ]);
        });
    }
};
