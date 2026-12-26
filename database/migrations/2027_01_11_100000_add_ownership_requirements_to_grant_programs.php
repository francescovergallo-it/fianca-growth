<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Il bando riservato, o più favorevole, alle imprese giovanili o femminili. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->json('ownership_requirements')->nullable()->after('eligible_company_sizes');
        });
    }

    public function down(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropColumn('ownership_requirements');
        });
    }
};
