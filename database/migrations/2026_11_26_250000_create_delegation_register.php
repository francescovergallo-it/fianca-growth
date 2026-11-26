<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro delle DELEGHE per firma e timbro — ⚠️ MODULO BLOCCATO.
 *
 * Si chiama `delegations` e non `mandates` perche' `mandates` esiste gia' ed e'
 * un'altra cosa: il MANDATO PROFESSIONALE, cioe' l'incarico con cui lo studio
 * viene pagato. Qui si parla di procure all'uso di firma e timbro, che non
 * hanno niente in comune con quello - e dare lo stesso nome a due cose diverse
 * sarebbe il modo di cercare un giorno le condizioni economiche in mezzo alle
 * deleghe.
 *
 * Perché esiste la tabella ma non la funzione
 * -------------------------------------------
 * Nella riunione è emersa l'ipotesi di caricare in piattaforma **firma e
 * timbro** del cliente. La consulente ha segnalato i rischi, ed è stato deciso
 * di **sentire un legale** e di predisporre un mandato per l'uso di timbro,
 * firma e firma digitale, con la parte sul trattamento dei dati personali.
 *
 * Quindi: questa migrazione crea il **registro dei mandati** — chi delega, chi
 * è delegato, per fare cosa, entro quali limiti, con quale documento firmato
 * allegato — e **niente altro**. Nessuna tabella per immagini di firma o
 * timbro, nessun campo per applicarle a un documento.
 *
 * Il registro serve adesso: i mandati esistono già su carta, e averli in un
 * posto solo con le loro scadenze è utile a prescindere dal parere legale.
 * L'**uso** di firma e timbro non si implementa finché Francesco non conferma
 * per iscritto che il parere è arrivato e quali usi autorizza.
 *
 * Le regole di sicurezza già decise, scritte qui perché non si perdano
 * ----------------------------------------------------------------------
 * 1. dopo il caricamento, i dati di firma e timbro **non sono più visibili né
 *    scaricabili dal cliente**, e sono accessibili solo al personale interno
 *    con un permesso dedicato — non a tutti gli editor;
 * 2. immagini cifrate a riposo, mai servite da URL pubblici, **mai inviate
 *    all'AI**;
 * 3. **nessuna applicazione automatica**: ogni uso su un documento è un'azione
 *    esplicita, con conferma, registrata (chi, quando, su quale documento, in
 *    base a quale mandato);
 * 4. la piattaforma **non conserva mai** PIN, OTP, password o credenziali di
 *    firma digitale o remota. La firma digitale resta nelle mani del titolare.
 *
 * Nessuna di queste regole è implementabile qui, perché la funzione non c'è:
 * stanno scritte perché il giorno in cui si implementa non vengano
 * riscoperte da zero.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delegations', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            /*
             * Il mandato è dell'impresa, e può riguardare una sola pratica.
             *
             * `grant_application_id` nullable: un mandato generale vale su
             * tutte le pratiche di quell'impresa, uno specifico su una. Senza
             * la distinzione, un mandato firmato per una pratica sembrerebbe
             * coprirle tutte.
             */
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();

            $table->foreignId('grant_application_id')->nullable()
                ->constrained('grant_applications')->nullOnDelete();

            /*
             * Chi delega: una persona dell'impresa, con il suo ruolo.
             *
             * Il ruolo conta: un mandato firmato da chi non ha i poteri non
             * è un mandato, e il nome da solo non dice se li avesse.
             */
            $table->foreignId('grantor_person_id')->nullable()
                ->constrained('client_people')->nullOnDelete();
            $table->string('grantor_name');
            $table->string('grantor_role')->nullable();

            // Chi è delegato: una persona dello studio.
            $table->foreignId('agent_user_id')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->string('agent_name');

            /*
             * L'oggetto e i LIMITI della delega, come testo.
             *
             * Non un elenco di permessi: un mandato è un documento scritto, e
             * ridurlo a caselle selezionate farebbe perdere le condizioni
             * («per la sola presentazione», «previa autorizzazione scritta»)
             * che sono la parte che conta.
             */
            $table->text('scope');
            $table->text('limits')->nullable();

            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();

            // Il mandato firmato: senza, la riga è un appunto, non un mandato.
            $table->foreignId('signed_document_id')->nullable()
                ->constrained('client_documents')->nullOnDelete();

            $table->date('revoked_at')->nullable();
            $table->text('revocation_note')->nullable();

            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['client_id', 'revoked_at'], 'delegation_client_revoked_idx');
            $table->index(['tenant_id', 'valid_to'], 'delegation_tenant_validity_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delegations');
    }
};
