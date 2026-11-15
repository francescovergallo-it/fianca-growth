<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('processes', function (Blueprint $table) {
            $table->enum('kind', ['process', 'procedure'])->default('process')->after('client_operator_id');
            $table->string('code', 50)->nullable()->after('kind');
            $table->foreignId('parent_process_id')->nullable()->after('code')->constrained('processes')->nullOnDelete();
            $table->unique(['project_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::table('processes', function (Blueprint $table) {
            $table->dropUnique('processes_project_id_code_unique');
            $table->dropConstrainedForeignId('parent_process_id');
            $table->dropColumn(['kind', 'code']);
        });
    }
};
