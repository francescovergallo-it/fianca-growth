<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_operators', function (Blueprint $table): void {
            $table->string('department')->nullable()->after('role');
        });

        Schema::table('processes', function (Blueprint $table): void {
            $table->unsignedInteger('process_number')->nullable()->after('project_id');
            $table->foreignId('client_operator_id')->nullable()->after('org_chart_id')->constrained('client_operators')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('processes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('client_operator_id');
            $table->dropColumn('process_number');
        });

        Schema::table('client_operators', function (Blueprint $table): void {
            $table->dropColumn('department');
        });
    }
};

