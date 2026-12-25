<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La validazione dei bandi: chi può farla, e la sua storia.
 *
 * Nessun bando cambia stato: chi era validato resta validato, e la sua
 * validazione entra nello storico con autore e data. La copia dei dati manca,
 * perché allora non si salvava. Il permesso nasce spento per tutti.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('can_validate_grants')->default(false);
        });

        Schema::create('grant_program_validations', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->default('default')->index();
            $table->foreignId('grant_program_id')->constrained('grant_programs')->cascadeOnDelete();

            // 'validated' = qualcuno ha validato, 'changed' = un dato rilevante è cambiato dopo.
            $table->string('event', 20);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            // Il nome resta anche se l'utente si elimina: la validazione ha un responsabile.
            $table->string('user_name')->nullable();
            $table->text('note')->nullable();
            $table->json('snapshot')->nullable();
            $table->json('changes')->nullable();
            $table->timestamps();
        });

        DB::table('grant_programs')
            ->leftJoin('users', 'users.id', '=', 'grant_programs.validated_by')
            ->where('grant_programs.validation_state', 'validata')
            ->whereNotNull('grant_programs.validated_at')
            ->orderBy('grant_programs.id')
            ->get(['grant_programs.id', 'grant_programs.tenant_id', 'validated_by', 'validated_at', 'users.name'])
            ->each(fn (object $row) => DB::table('grant_program_validations')->insert([
                'tenant_id' => $row->tenant_id,
                'grant_program_id' => $row->id,
                'event' => 'validated',
                'user_id' => $row->validated_by,
                'user_name' => $row->name,
                'note' => null,
                'created_at' => $row->validated_at,
                'updated_at' => $row->validated_at,
            ]));
    }

    public function down(): void
    {
        // Lo stato nuovo non esiste nel codice di prima: torna a quello più prudente.
        DB::table('grant_programs')->where('validation_state', 'da_rivalidare')->update(['validation_state' => 'da_validare']);

        Schema::dropIfExists('grant_program_validations');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('can_validate_grants');
        });
    }
};
