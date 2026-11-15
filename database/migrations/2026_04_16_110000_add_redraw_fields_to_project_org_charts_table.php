<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_org_charts', function (Blueprint $table): void {
            $table->string('redrawn_storage_path')->nullable()->after('storage_path');
            $table->string('redraw_status')->default('pending')->after('redrawn_storage_path');
            $table->text('redraw_error')->nullable()->after('redraw_status');
            $table->timestamp('redrawn_generated_at')->nullable()->after('redraw_error');
        });
    }

    public function down(): void
    {
        Schema::table('project_org_charts', function (Blueprint $table): void {
            $table->dropColumn([
                'redrawn_storage_path',
                'redraw_status',
                'redraw_error',
                'redrawn_generated_at',
            ]);
        });
    }
};

