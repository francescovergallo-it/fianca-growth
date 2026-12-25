<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Le fonti ufficiali di un bando, da ricontrollare nel tempo, e le edizioni.
 *
 * Solo aggiunte. Il link ufficiale già scritto diventa la prima fonte di ogni
 * bando: stato, date e validazione non si toccano.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grant_program_sources', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 64)->default('default')->index();
            $table->foreignId('grant_program_id')->constrained('grant_programs')->cascadeOnDelete();
            $table->string('role', 20);
            $table->string('name');
            $table->string('url', 2048);

            // Pagine che si aprono solo con l'accesso o solo nel browser: le guarda una persona.
            $table->boolean('is_manual')->default(false);
            $table->boolean('is_active')->default(true);

            // L'ultima lettura riuscita. Un errore non la tocca.
            $table->string('read_notice', 20)->nullable();
            $table->string('read_status', 20)->nullable();
            $table->date('read_deadline')->nullable();
            $table->boolean('read_exhaustion')->default(false);
            $table->boolean('reopened_hint')->default(false);
            $table->text('read_excerpt')->nullable();
            $table->foreignId('read_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->unsignedInteger('failures')->default(0);
            $table->string('etag', 500)->nullable();
            $table->string('last_modified', 100)->nullable();

            // La lettura che una persona ha già guardato e scelto di non seguire.
            $table->string('dismissed_token', 64)->nullable();

            // Com'era la pagina l'ultima volta che qualcuno l'ha guardata.
            $table->longText('baseline_text')->nullable();
            $table->longText('page_text')->nullable();
            $table->json('text_changes')->nullable();
            $table->timestamps();
        });

        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->boolean('sources_conflict')->default(false);
            $table->foreignId('previous_edition_id')->nullable()->constrained('grant_programs')->nullOnDelete();
        });

        $now = now();

        DB::table('grant_programs')->whereNotNull('official_url')->where('official_url', '!=', '')
            ->orderBy('id')->get(['id', 'tenant_id', 'official_url'])
            ->each(fn (object $row) => DB::table('grant_program_sources')->insert([
                'tenant_id' => $row->tenant_id,
                'grant_program_id' => $row->id,
                'role' => 'info',
                'name' => 'Pagina ufficiale del bando',
                'url' => $row->official_url,
                'created_at' => $now,
                'updated_at' => $now,
            ]));
    }

    public function down(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('previous_edition_id');
            $table->dropColumn('sources_conflict');
        });

        Schema::dropIfExists('grant_program_sources');
    }
};
