<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quando chiude l'esercizio del cliente.
 *
 * Serve a una cosa sola, ma seria: il plafond de minimis della **pesca e
 * acquacoltura** non si conta su un periodo mobile di 36 mesi, si conta su
 * **tre esercizi finanziari dell'impresa** (Reg. UE 717/2014 art. 3 par. 2).
 * Validato il 26/11/2026.
 *
 * La differenza non è accademica. Un'impresa che chiude il 30 giugno, il 1°
 * luglio entra nel suo quarto esercizio: con il conteggio mobile un aiuto di
 * 35 mesi fa risulta ancora dentro il periodo e consuma plafond che in realtà
 * si è già liberato — e il verso opposto è peggio, perché un aiuto appena
 * fuori dai 36 mesi può essere ancora dentro il terzo esercizio e la capienza
 * dichiarata non esiste.
 *
 * Due colonne e non una data: l'esercizio si ripete ogni anno, quindi quello
 * che serve è **giorno e mese** di chiusura. Salvare una data intera
 * costringerebbe a ignorarne l'anno, cioè a tenere un dato che mente su se
 * stesso.
 *
 * Nullable di proposito: quasi tutte le società italiane chiudono il 31
 * dicembre, e obbligare a dichiararlo su ogni anagrafica per una regola che
 * riguarda il solo settore pesca sarebbe un campo in più per tutti. Quando
 * manca, il calcolo assume il 31/12 **e lo dichiara**: un'assunzione detta si
 * può correggere, una nascosta no.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->unsignedTinyInteger('fiscal_year_end_month')->nullable()->after('company_size');
            $table->unsignedTinyInteger('fiscal_year_end_day')->nullable()->after('fiscal_year_end_month');
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->dropColumn(['fiscal_year_end_month', 'fiscal_year_end_day']);
        });
    }
};
