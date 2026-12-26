<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Gli importi che cambiano con il tipo d'impresa: un numero solo ingannerebbe. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->text('amount_notes')->nullable()->after('max_investment_amount');
        });
    }

    public function down(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropColumn('amount_notes');
        });
    }
};
