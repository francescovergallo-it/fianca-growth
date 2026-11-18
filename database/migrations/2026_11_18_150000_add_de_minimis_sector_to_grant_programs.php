<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * In quale settore de minimis ricade una misura.
 *
 * Serve a sapere **quale plafond** consuma un aiuto: i massimali sono per
 * settore (generale, agricoltura, pesca, SIEG) e sono diversi di un ordine di
 * grandezza. Senza questo dato, un contributo agricolo verrebbe scalato dal
 * plafond generale — e l'azienda risulterebbe capiente quando non lo è.
 *
 * **Nullable di proposito.** Un bando per cui nessuno ha dichiarato il settore
 * non viene assegnato d'ufficio al generale in silenzio: il calcolo lo assume,
 * e lo **dichiara** nell'interfaccia. Mettere un default a `general`
 * nasconderebbe l'assunzione dentro un numero che sembra certo.
 *
 * È un dato del catalogo, non del codice: cambia da bando a bando e lo compila
 * chi legge il provvedimento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->string('de_minimis_sector', 30)->nullable()->after('aid_scheme');
        });
    }

    public function down(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropColumn('de_minimis_sector');
        });
    }
};
