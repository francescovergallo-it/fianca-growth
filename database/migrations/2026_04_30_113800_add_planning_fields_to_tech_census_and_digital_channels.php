<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tech_census', function (Blueprint $table) {
            $table->enum('planning_stage', ['as_is', 'innovation', 'communication'])
                ->default('as_is')
                ->after('project_id');
            $table->enum('asset_domain', ['software', 'hardware', 'hybrid'])
                ->default('software')
                ->after('tool_category');
            $table->text('criticality_reference')
                ->nullable()
                ->after('integration_with');
        });

        Schema::table('digital_channels', function (Blueprint $table) {
            $table->enum('channel_stage', ['current', 'to_adopt'])
                ->default('current')
                ->after('project_id');
        });
    }

    public function down(): void
    {
        Schema::table('digital_channels', function (Blueprint $table) {
            $table->dropColumn('channel_stage');
        });

        Schema::table('tech_census', function (Blueprint $table) {
            $table->dropColumn([
                'planning_stage',
                'asset_domain',
                'criticality_reference',
            ]);
        });
    }
};
