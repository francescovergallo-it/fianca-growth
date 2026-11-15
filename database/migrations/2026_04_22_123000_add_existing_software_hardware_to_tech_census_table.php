<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tech_census', function (Blueprint $table) {
            $table->text('existing_software')->nullable()->after('vendor_company');
            $table->text('existing_hardware')->nullable()->after('existing_software');
        });
    }

    public function down(): void
    {
        Schema::table('tech_census', function (Blueprint $table) {
            $table->dropColumn([
                'existing_software',
                'existing_hardware',
            ]);
        });
    }
};
