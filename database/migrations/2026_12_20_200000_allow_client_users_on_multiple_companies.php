<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Una persona, più aziende.
 *
 * `users.client_id` resta, e diventa l'azienda su cui la persona sta
 * lavorando ADESSO: tutta l'Area Cliente filtra già su quella colonna, e così
 * vede sempre un'azienda sola. L'elenco di quelle che può aprire sta qui.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_user_companies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'client_id']);
        });

        DB::table('users')
            ->where('role', 'client')
            ->whereNotNull('client_id')
            ->orderBy('id')
            ->each(function (object $user): void {
                DB::table('client_user_companies')->insert([
                    'user_id' => $user->id,
                    'client_id' => $user->client_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });

        /*
         * Il consenso è dell'azienda: chi lo presta per una non lo ha prestato
         * per l'altra. Prima il vincolo nuovo e poi via il vecchio, perché
         * MariaDB pretende sempre un indice sotto la chiave esterna.
         */
        Schema::table('client_area_text_acceptances', function (Blueprint $table): void {
            $table->unique(['client_area_text_id', 'user_id', 'client_id'], 'cat_acceptances_text_user_client_unique');
        });
        Schema::table('client_area_text_acceptances', function (Blueprint $table): void {
            $table->dropUnique(['client_area_text_id', 'user_id']);
        });

        // Di quale azienda parla la conversazione. Vuoto per lo staff.
        Schema::table('assistant_conversations', function (Blueprint $table): void {
            $table->foreignId('client_id')->nullable()->after('user_id')->constrained()->cascadeOnDelete();
        });

        DB::table('users')
            ->where('role', 'client')
            ->whereNotNull('client_id')
            ->orderBy('id')
            ->each(function (object $user): void {
                DB::table('assistant_conversations')
                    ->where('user_id', $user->id)
                    ->update(['client_id' => $user->client_id]);
            });
    }

    public function down(): void
    {
        Schema::table('assistant_conversations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('client_id');
        });

        Schema::table('client_area_text_acceptances', function (Blueprint $table): void {
            $table->unique(['client_area_text_id', 'user_id']);
        });
        Schema::table('client_area_text_acceptances', function (Blueprint $table): void {
            $table->dropUnique('cat_acceptances_text_user_client_unique');
        });

        Schema::dropIfExists('client_user_companies');
    }
};
