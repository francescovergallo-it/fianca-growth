<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * I dati che servono per aggregare associate e collegate.
 *
 * Le regole sono arrivate con la validazione del 26/11/2026 (Allegato I
 * Reg. UE 651/2014 artt. 3 e 6). Per applicarle mancavano quattro dati, e
 * senza di essi l'aggregazione si poteva solo approssimare — cioè sbagliare
 * in silenzio.
 *
 * 1. IL VERSO
 * -----------
 * Si registrava solo cosa il cliente possiede. La norma guarda le
 * partecipazioni «immediatamente a monte o a valle»: senza quelle **in
 * entrata**, un cliente controllato da una grande impresa risultava autonomo,
 * restava micro, si presentava con l'intensità della micro e la domanda cadeva
 * in istruttoria. È il caso che la validazione ha indicato come il più
 * dannoso.
 *
 * 2. I DIRITTI DI VOTO
 * --------------------
 * La regola usa la percentuale **più alta fra capitale e voti**, che non
 * coincidono: una quota del 20% con voto maggiorato può dare il controllo.
 * Con il solo capitale quel caso risultava «ininfluente».
 *
 * 3. L'ENTE PUBBLICO
 * ------------------
 * Una partecipazione pubblica pari o superiore al 25% rende l'impresa **non
 * PMI**, fuori da qualunque formula sulle soglie. Senza distinguere l'ente
 * pubblico da un socio qualunque, quella regola non si può applicare.
 *
 * 4. L'INVESTITORE ESCLUSO
 * ------------------------
 * Fino al 50% non rendono associata l'impresa: società pubbliche di
 * partecipazione, venture capital, business angel entro 1.250.000 euro,
 * università e centri di ricerca senza scopo di lucro, investitori
 * istituzionali, enti locali piccoli. Senza il flag, un fondo al 30%
 * trasformerebbe l'azienda in associata e ne gonfierebbe i dati di gruppo:
 * l'errore nel verso opposto, che fa perdere l'agevolazione a chi ne ha
 * diritto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_participations', function (Blueprint $table): void {
            /*
             * `out` = il nostro cliente possiede l'altra impresa.
             * `in`  = l'altra impresa possiede il nostro cliente.
             *
             * Default `out` perché è il verso di tutte le righe esistenti:
             * erano le sole registrabili.
             */
            $table->string('direction', 8)->default('out')->after('owner_client_id');

            // Nullo = non dichiarato, e allora vale il capitale. Non si
            // assume che i voti seguano le quote: spesso è vero, non sempre.
            $table->decimal('voting_percent', 5, 2)->nullable()->after('ownership_percent');

            $table->boolean('is_public_entity')->default(false)->after('voting_percent');

            /*
             * Il tipo di investitore escluso, quando lo è. Nullo = socio
             * ordinario.
             *
             * Una stringa e non un booleano: quale eccezione si applica va
             * scritto, perché i limiti sono diversi (il business angel ha un
             * tetto di 1.250.000 euro) e fra un anno nessuno ricorda perché
             * quel 30% non contava.
             */
            $table->string('investor_exception', 48)->nullable()->after('is_public_entity');

            $table->index(['owner_client_id', 'direction'], 'participations_owner_direction_idx');
        });
    }

    public function down(): void
    {
        Schema::table('client_participations', function (Blueprint $table): void {
            $table->dropIndex('participations_owner_direction_idx');
            $table->dropColumn([
                'direction',
                'voting_percent',
                'is_public_entity',
                'investor_exception',
            ]);
        });
    }
};
