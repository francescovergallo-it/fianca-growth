<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le pratiche portate in Growth a domanda già presentata: quando è cominciato
 * l'import, e i dati letti dai documenti che aspettano una conferma.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_applications', function (Blueprint $table): void {
            $table->timestamp('import_started_at')->nullable()->after('final_reporting_due_date');
            $table->json('import_facts')->nullable()->after('import_started_at');
        });
    }

    public function down(): void
    {
        Schema::table('grant_applications', function (Blueprint $table): void {
            $table->dropColumn(['import_started_at', 'import_facts']);
        });
    }
};
