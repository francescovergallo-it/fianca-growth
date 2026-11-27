<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Timbro e firma grafica del cliente: la conservazione e l'uso autorizzati.
 *
 * Il 27/11/2026 il committente ha confermato che il parere legale è arrivato e
 * autorizza DUE usi, e solo quelli:
 *
 * 1. **conservare** in piattaforma l'immagine di timbro e firma (grafica) del
 *    cliente, cifrata;
 * 2. **apporli a moduli generati dalla piattaforma**, da parte di un operatore
 *    con un permesso dedicato, con conferma esplicita e registro di ogni uso,
 *    in base a una delega in vigore.
 *
 * Restano ESCLUSI, e lo schema non ha nemmeno dove metterli: la firma digitale
 * (nessuna colonna per PIN, OTP, password o credenziali), l'applicazione
 * automatica (ogni uso ha un autore e una conferma), l'uso su documenti non
 * generati dalla piattaforma.
 *
 * Le immagini stanno sul disco CIFRATE: nella tabella c'è il percorso del file
 * cifrato e l'impronta dell'originale, mai l'immagine.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Il permesso dedicato: non lo ha nessuno finché qualcuno non lo dà.
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('can_use_client_signatures')->default(false);
        });

        /*
         * Una delega autorizza l'uso di timbro e firma solo se lo DICE.
         *
         * Non si deduce dal testo dell'oggetto: «delega alla presentazione
         * della domanda» non è una procura a timbrare, e un controllo che
         * cercasse parole nel testo lo scambierebbe per tale.
         */
        Schema::table('delegations', function (Blueprint $table): void {
            $table->boolean('covers_signature_use')->default(false)->after('limits');
        });

        Schema::create('signature_assets', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();

            // 'timbro' o 'firma'. Uno attivo per tipo: il nuovo sostituisce il vecchio.
            $table->string('kind', 10);

            $table->string('disk', 40);
            $table->string('path', 500);
            $table->string('mime_type', 40);
            $table->unsignedInteger('size_bytes');
            $table->char('plain_sha256', 64);

            // Da dove è arrivato: dall'impresa o caricato dallo studio per suo conto.
            $table->string('uploaded_via', 10);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('revoke_reason')->nullable();

            $table->timestamps();

            $table->index(['client_id', 'kind', 'revoked_at'], 'signature_assets_active_idx');
        });

        Schema::create('signature_usages', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            /*
             * restrictOnDelete: il registro degli usi non perde le righe.
             *
             * Un uso documentato deve restare ricostruibile anche se timbro o
             * delega vengono tolti; le immagini si revocano, non si cancellano.
             */
            $table->foreignId('signature_asset_id')->constrained('signature_assets')->restrictOnDelete();
            $table->foreignId('delegation_id')->constrained('delegations')->restrictOnDelete();
            $table->foreignId('grant_application_id')->nullable()->constrained('grant_applications')->nullOnDelete();

            $table->string('module', 60);
            $table->foreignId('output_document_id')->nullable()->constrained('client_documents')->nullOnDelete();

            $table->foreignId('used_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('used_at');
            $table->text('confirmation');

            $table->timestamps();

            $table->index(['signature_asset_id', 'used_at'], 'signature_usages_asset_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signature_usages');
        Schema::dropIfExists('signature_assets');

        Schema::table('delegations', function (Blueprint $table): void {
            $table->dropColumn('covers_signature_use');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('can_use_client_signatures');
        });
    }
};
