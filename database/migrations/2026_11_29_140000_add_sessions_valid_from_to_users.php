<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Da quando valgono le sessioni di una persona.
 *
 * La scrive `fianca:hub-revoche` quando l'hub dice che qualcuno è stato
 * spento, ha reimpostato la password o cambiato il secondo fattore: ogni
 * sessione aperta prima di quel momento si chiude alla richiesta successiva.
 * Come in Contract.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('sessioni_valide_da')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('sessioni_valide_da');
        });
    }
};
