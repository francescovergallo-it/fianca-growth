<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tech_census', function (Blueprint $table) {
            $table->string('service_type')->nullable()->after('tool_name');
            $table->decimal('startup_cost', 10, 2)->nullable()->after('service_type');
            $table->decimal('maintenance_cost', 10, 2)->nullable()->after('startup_cost');
            $table->string('commercial_contact')->nullable()->after('maintenance_cost');
            $table->string('vendor_company')->nullable()->after('commercial_contact');
            $table->string('quote_file_path')->nullable()->after('vendor_company');
            $table->string('quote_file_name')->nullable()->after('quote_file_path');
        });
    }

    public function down(): void
    {
        Schema::table('tech_census', function (Blueprint $table) {
            $table->dropColumn([
                'service_type',
                'startup_cost',
                'maintenance_cost',
                'commercial_contact',
                'vendor_company',
                'quote_file_path',
                'quote_file_name',
            ]);
        });
    }
};
