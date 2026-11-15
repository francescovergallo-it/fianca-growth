<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nuovo modello ruoli: admin / editor / viewer / client.
 *
 * `users.role` era un enum con default 'collaborator'. Diventa una stringa
 * nullable con default NULL: un utente senza ruolo non accede a nulla
 * (vedi App\Http\Middleware\EnsureUserIsActivated).
 *
 * Mappatura dati: collaborator -> editor. admin e client restano invariati.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 20)->nullable()->default(null)->change();
        });

        DB::table('users')->where('role', 'collaborator')->update(['role' => 'editor']);
        DB::table('users')->where('role', '')->update(['role' => null]);
    }

    public function down(): void
    {
        // 'viewer' non esiste nel vecchio modello: rientra come collaborator,
        // cosi come gli utenti senza ruolo (il vecchio default era collaborator).
        DB::table('users')->where('role', 'editor')->update(['role' => 'collaborator']);
        DB::table('users')->where('role', 'viewer')->update(['role' => 'collaborator']);
        DB::table('users')->whereNull('role')->update(['role' => 'collaborator']);

        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['admin', 'collaborator', 'client'])->default('collaborator')->change();
        });
    }
};
