<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tech_census', function (Blueprint $table) {
            $table->text('backup_systems')->nullable()->after('existing_hardware');
            $table->text('cloud_external_services')->nullable()->after('backup_systems');
        });
    }

    public function down(): void
    {
        Schema::table('tech_census', function (Blueprint $table) {
            $table->dropColumn([
                'backup_systems',
                'cloud_external_services',
            ]);
        });
    }
};
