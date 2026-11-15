<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->string('rea_number', 50)->nullable()->after('fiscal_code');
            $table->string('pec', 255)->nullable()->after('contact_email');
            $table->string('ateco_code', 50)->nullable()->after('sector');
            $table->string('ateco_description')->nullable()->after('ateco_code');
            $table->decimal('share_capital', 15, 2)->nullable()->after('legal_form');
            $table->string('registered_office_address')->nullable()->after('address');
            $table->string('registered_office_city', 100)->nullable()->after('registered_office_address');
            $table->string('registered_office_province', 5)->nullable()->after('registered_office_city');
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn([
                'rea_number',
                'pec',
                'ateco_code',
                'ateco_description',
                'share_capital',
                'registered_office_address',
                'registered_office_city',
                'registered_office_province',
            ]);
        });
    }
};
