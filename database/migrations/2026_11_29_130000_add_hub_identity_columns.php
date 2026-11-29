<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * L'identità passa dall'hub FIANCA (docs/HUB_IDENTITA.md).
 *
 * - `users.hub_utente_id`: l'id della persona sull'hub, la chiave vera.
 *   L'email cambia, l'id no: chi cambia indirizzo sull'hub deve ritrovare
 *   le sue pratiche, non un'utenza vuota.
 * - `users.password` diventa facoltativa: con l'accesso dall'hub Growth non
 *   tiene password. Resta la colonna finché l'accesso locale serve ancora
 *   (interruttore `FIANCA_HUB_ACCESSO`); si toglie quando l'hub è l'unica via.
 * - `tenants.hub_cliente_id`: lo studio di Growth corrisponde al cliente
 *   dell'hub che ha la licenza.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('hub_utente_id')->nullable()->unique();
            $table->string('password')->nullable()->change();
        });

        Schema::table('tenants', function (Blueprint $table): void {
            $table->unsignedBigInteger('hub_cliente_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropUnique(['hub_cliente_id']);
            $table->dropColumn('hub_cliente_id');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['hub_utente_id']);
            $table->dropColumn('hub_utente_id');
        });
    }
};
