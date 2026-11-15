<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('processes', function (Blueprint $table): void {
            $table->foreignId('org_chart_id')
                ->nullable()
                ->after('project_id')
                ->constrained('project_org_charts')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('processes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('org_chart_id');
        });
    }
};

