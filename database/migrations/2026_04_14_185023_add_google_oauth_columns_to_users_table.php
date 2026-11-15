<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('google_workspace_id')->nullable()->after('client_id');
            $table->string('google_workspace_email')->nullable()->after('google_workspace_id');
            $table->json('google_workspace_token')->nullable()->after('google_workspace_email');
            $table->timestamp('google_workspace_connected_at')->nullable()->after('google_workspace_token');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'google_workspace_id',
                'google_workspace_email',
                'google_workspace_token',
                'google_workspace_connected_at',
            ]);
        });
    }
};
