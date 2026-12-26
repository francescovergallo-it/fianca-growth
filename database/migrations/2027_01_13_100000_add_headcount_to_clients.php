<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gli addetti dell'intera impresa, come li riporta la visura. Non sono le ULA
 * dei bilanci (`client_financials.employees_ula`) né gli addetti di una sede.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->unsignedInteger('employees_count')->nullable()->after('company_size');
            $table->date('employees_counted_on')->nullable()->after('employees_count');
            $table->string('employees_source', 20)->nullable()->after('employees_counted_on');
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->dropColumn(['employees_count', 'employees_counted_on', 'employees_source']);
        });
    }
};
