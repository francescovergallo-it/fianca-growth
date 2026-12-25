<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Quanto costerebbe una lettura ferma in attesa di un sì. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_program_readings', function (Blueprint $table): void {
            $table->decimal('estimated_cost', 8, 2)->nullable()->after('problems');
        });
    }

    public function down(): void
    {
        Schema::table('grant_program_readings', function (Blueprint $table): void {
            $table->dropColumn('estimated_cost');
        });
    }
};
