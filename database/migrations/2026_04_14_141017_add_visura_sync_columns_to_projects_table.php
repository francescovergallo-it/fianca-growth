<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('last_visura_drive_file_id')->nullable()->after('google_drive_folder_id');
            $table->timestamp('last_visura_synced_at')->nullable()->after('last_visura_drive_file_id');
            $table->enum('visura_sync_status', ['idle', 'queued', 'processing', 'synced', 'error'])
                ->default('idle')
                ->after('last_visura_synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn([
                'last_visura_drive_file_id',
                'last_visura_synced_at',
                'visura_sync_status',
            ]);
        });
    }
};
