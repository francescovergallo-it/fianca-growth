<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->string('grant_practice_analysis_status')->default('idle')->after('visura_sync_status');
            $table->text('grant_practice_analysis_error')->nullable()->after('grant_practice_analysis_status');
            $table->timestamp('grant_practice_analysis_completed_at')->nullable()->after('grant_practice_analysis_error');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn([
                'grant_practice_analysis_status',
                'grant_practice_analysis_error',
                'grant_practice_analysis_completed_at',
            ]);
        });
    }
};

