<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - must_change_password: obbliga il cambio password al primo accesso
 *   (usata dal seeder admin con password generata e dagli inviti).
 * - client_sub_role: predisposizione per client_owner / client_member.
 *   Non attiva in Fase 1: resta NULL per tutti.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_change_password')->default(false)->after('role');
            $table->string('client_sub_role', 20)->nullable()->after('client_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['must_change_password', 'client_sub_role']);
        });
    }
};
