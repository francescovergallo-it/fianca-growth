<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Impostazioni modificabili dall'admin dall'interfaccia (SMTP, chiavi AI,
 * controllo accessi) senza mettere mano al file .env.
 *
 * I valori segreti sono cifrati con la APP_KEY (colonna is_encrypted) e non
 * tornano mai in chiaro al frontend: l'interfaccia ne mostra solo una maschera.
 * Il .env resta la fonte di riserva: una chiave assente qui ricade sul valore
 * d'ambiente, così l'applicazione funziona anche a tabella vuota.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->longText('value')->nullable();
            $table->boolean('is_encrypted')->default(false);
            $table->string('group', 40)->index();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_settings');
    }
};
