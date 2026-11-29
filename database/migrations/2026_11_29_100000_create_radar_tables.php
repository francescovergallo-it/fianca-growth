<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Il radar bandi: gli avvisi trovati sulle fonti pubbliche, prima del catalogo.
 *
 * Porta dentro la piattaforma il programma radar-bandi (Python, 18/10/2026).
 * Una voce del radar NON è un bando del catalogo: è un avviso letto da una
 * pagina web, classificato da espressioni regolari. Diventa una bozza nel
 * catalogo solo quando un amministratore la promuove, e da lì segue la regola
 * di sempre: nasce `da_validare`.
 *
 * Il catalogo è condiviso fra tenant, e il radar con lui: nessun `tenant_id`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('radar_items', function (Blueprint $table): void {
            $table->id();

            // Identità stabile: l'impronta dell'URL senza query, oppure di
            // fonte + titolo quando l'URL manca. È la chiave per riconoscere
            // alla seconda raccolta un avviso già visto.
            $table->string('uid', 40)->unique();

            $table->string('source_key', 80)->index();
            $table->string('source_name')->nullable();
            $table->string('level', 20)->nullable();

            $table->string('title', 500);
            $table->text('url');
            $table->text('summary')->nullable();
            $table->longText('body')->nullable();

            $table->date('published_on')->nullable();
            $table->date('deadline_on')->nullable()->index();

            $table->json('themes')->nullable();
            $table->string('category', 40)->nullable();
            $table->decimal('score', 4, 2)->default(0)->index();
            $table->json('score_detail')->nullable();

            // aperto | sospeso | chiuso | prorogato, oppure nullo se il testo
            // non lo dice. Nullo non vuol dire aperto.
            $table->string('notice_status', 20)->nullable();

            // Cambia quando cambiano titolo, sommario, scadenza o stato
            // dell'avviso: è così che si vede una proroga o una rettifica.
            $table->string('content_hash', 40)->nullable();

            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_changed_at')->nullable();

            // nuovo | aggiornato | visto | scartato | promosso | scaduto
            $table->string('status', 20)->default('nuovo')->index();
            $table->text('discard_reason')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();

            $table->foreignId('grant_program_id')->nullable()->constrained('grant_programs')->nullOnDelete();

            // La scheda operativa estratta dal modello: SOLO quello che c'è
            // scritto, null dove il testo tace. È un aiuto alla lettura, non
            // un dato del catalogo.
            $table->json('sheet')->nullable();
            $table->timestamp('sheet_generated_at')->nullable();

            $table->timestamps();
        });

        Schema::create('radar_source_health', function (Blueprint $table): void {
            $table->id();
            $table->string('source_key', 80)->unique();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->text('message')->nullable();
            // Fallimenti consecutivi: uno solo non vuol dire niente (il MIMIT
            // risponde a intermittenza), tre di fila vogliono dire che il
            // sito è cambiato.
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamps();
        });

        Schema::create('radar_runs', function (Blueprint $table): void {
            $table->id();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('sources_ok')->default(0);
            $table->unsignedInteger('sources_failed')->default(0);
            $table->unsignedInteger('new_items')->default(0);
            $table->unsignedInteger('updated_items')->default(0);
            $table->unsignedInteger('discarded_items')->default(0);
            $table->json('detail')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('radar_runs');
        Schema::dropIfExists('radar_source_health');
        Schema::dropIfExists('radar_items');
    }
};
