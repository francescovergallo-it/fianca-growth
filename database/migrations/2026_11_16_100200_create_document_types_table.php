<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catalogo dei tipi di documento.
 *
 * Esiste come tabella e non come enum perché i bandi chiedono documenti che
 * non si possono prevedere, e l'operatore deve poterne aggiungere uno senza
 * aspettare un rilascio.
 *
 * `default_validity_days` è ciò che rende possibile il riuso: una visura
 * caricata una volta vale per tutte le pratiche aperte finché non scade.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_types', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->text('description')->nullable();

            // Giorni di validità dalla data del documento. NULL = non scade.
            // DA VALIDARE CON SERENA per visura e DURC.
            $table->unsignedSmallInteger('default_validity_days')->nullable();

            // Documento dell'azienda, riusabile fra pratiche diverse (visura,
            // bilancio, statuto) invece che specifico di una pratica.
            $table->boolean('is_base_document')->default(false);

            // Documenti come il bilancio hanno senso solo con l'anno.
            $table->boolean('requires_year')->default(false);

            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_base_document', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_types');
    }
};
