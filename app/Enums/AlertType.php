<?php

namespace App\Enums;

/**
 * Tipi di avviso.
 *
 * Enum e non stringhe libere: i filtri della pagina si generano da qui, e un
 * errore di battitura creerebbe un tipo fantasma che nessuno cerca mai.
 *
 * Ogni tipo dichiara se è generato da un EVENTO (una spesa confermata, un
 * documento caricato) o da un controllo SCHEDULATO (scadenze, pratiche ferme).
 * La distinzione serve al comando giornaliero, che deve rigenerare solo i
 * secondi: rigenerare quelli a evento li duplicherebbe.
 */
enum AlertType: string
{
    // Scadenze (schedulati)
    case DocumentExpiring = 'document_expiring';
    case DocumentExpired = 'document_expired';
    case ApplicationDeadline = 'application_deadline';
    case ProgramWindowClosing = 'program_window_closing';

    /* Del bando, non di un cliente: solo interno, senza `client_id`. */
    case ProgramDeadlineUnverified = 'program_deadline_unverified';

    /* Una pratica è entrata in una fase che il bando non ha ancora configurato. */
    case ProgramPhaseToConfigure = 'program_phase_to_configure';

    /* Bandi che aspettano una validazione: uno per studio, solo a chi può validare. */
    case ProgramsToValidate = 'programs_to_validate';

    /** File caricati in blocco che Growth non ha saputo riconoscere. Uno per persona. */
    case DocumentsToRecognize = 'documents_to_recognize';

    /* Un bando chiuso o sospeso sembra riaprire: lo dice una fonte, lo conferma una persona. */
    case ProgramReopening = 'program_reopening';

    /* Una fonte dice altro, le fonti si contraddicono, la pagina ha novità. */
    case ProgramSourceDiffers = 'program_source_differs';

    // Stato della pratica (schedulati)
    case StaleApplication = 'stale_application';
    case MissingMandatoryDocuments = 'missing_mandatory_documents';

    // Regole e importi (schedulati)
    case GrantRuleViolated = 'grant_rule_violated';
    case DeMinimisNearCeiling = 'de_minimis_near_ceiling';
    case DeMinimisExceeded = 'de_minimis_exceeded';

    // Pagamenti e spese (schedulati)
    case UnpaidInvoice = 'unpaid_invoice';

    /* La pratica vuole CUP o CIG in fattura, e mancano o sono diversi. */
    case InvoiceCodes = 'invoice_codes';
    case PaymentWithoutGrantReference = 'payment_without_grant_reference';
    case ExpenseWithoutCategory = 'expense_without_category';

    // A evento
    /*
     * Documento d'identita' di un amministratore o di un socio.
     *
     * Distinto da `DocumentExpiring`, che riguarda i documenti dell'azienda:
     * qui il documento e' di una PERSONA, e il messaggio deve dire di chi -
     * altrimenti chi legge l'avviso non sa a chi telefonare.
     */
    /*
     * Un documento CHIESTO e non arrivato entro la scadenza.
     *
     * Diverso da `MissingMandatoryDocuments`, che guarda cosa manca a una
     * pratica: qui c'e' stato un atto - qualcuno l'ha chiesto, in una data
     * precisa - e il cliente non ha risposto. E' la differenza fra «manca» e
     * «ve l'abbiamo chiesto il 3 marzo».
     */
    case DocumentRequestOverdue = 'document_request_overdue';

    case IdentityDocumentExpiring = 'identity_document_expiring';
    case IdentityDocumentExpired = 'identity_document_expired';

    /*
     * La sede non copre il vincolo del bando.
     *
     * Il titolo di disponibilita' e' valido ORA e insufficiente per la misura:
     * la locazione scade prima della fine del vincolo, e il controllo dopo
     * l'erogazione trova un'azienda senza titolo sulla sede finanziata. E' il
     * caso che nessun controllo di scadenza vedeva, perche' il documento alla
     * data della domanda era in regola.
     */
    case SiteTitleShorterThanRetention = 'site_title_shorter_than_retention';

    /*
     * Carta d'identita' cartacea e finestra che si chiude.
     *
     * Non e' una scadenza del documento: il documento puo' essere valido
     * ancora per anni. E' una data oltre la quale quel FORMATO non vale verso
     * la pubblica amministrazione, e nessun controllo di scadenza la vedeva.
     */
    case PaperIdentityCardDeadline = 'paper_identity_card_deadline';

    /*
     * Pagamenti sospesi su un acquisto.
     *
     * Non e' «la fattura non e' pagata»: e' «questo acquisto ha un residuo da
     * pagare e il termine si avvicina». La differenza conta perche' il termine
     * ultimo e' la fine del periodo di realizzazione: dopo, il bonifico non si
     * puo' piu' fare e la spesa non si rendiconta.
     */
    case SuspendedPayments = 'suspended_payments';

    /*
     * Richiesta d'integrazione dalla Regione in scadenza.
     *
     * Il termine decorre dalla PEC, che arriva al CLIENTE: il tempo fra
     * l'arrivo e il momento in cui lo studio lo sa e' tempo tolto alla
     * risposta, e non si recupera. L'avviso serve a non perdere anche il
     * resto.
     */
    case IntegrationRequestDue = 'integration_request_due';

    /* Una comunicazione del registro aspetta una risposta. */
    case CommunicationReplyDue = 'communication_reply_due';

    /* Un canone di leasing scaduto e non pagato. */
    case LeaseInstalmentOverdue = 'lease_instalment_overdue';

    case DocumentRejected = 'document_rejected';
    case PlanVariantCreated = 'plan_variant_created';

    /*
     * Una lavorazione (o la responsabilità di una pratica) affidata a una
     * persona dello studio.
     *
     * A evento, e mai schedulato: nasce dall'assegnazione, non da un ricalcolo,
     * e il comando giornaliero chiude gli avvisi schedulati che non rigenera.
     * Un filo solo per persona+pratica (stessa dedupe_key): più lavorazioni
     * della stessa pratica alla stessa persona aggiornano l'avviso, non lo
     * moltiplicano. Lo chiudiamo a mano quando quella persona non ha più nulla
     * da seguire sulla pratica (vedi WorkAssignmentAlerts).
     */
    case WorkAssigned = 'work_assigned';

    /*
     * Richiesta scritta dal cliente dall'Area Cliente.
     *
     * A evento, e non deve mai diventare schedulato: il comando giornaliero
     * chiude gli avvisi schedulati che non ricalcola, e una richiesta di un
     * cliente verrebbe chiusa la mattina dopo senza che nessuno l'abbia
     * letta.
     */
    case ClientRequest = 'client_request';

    /*
     * «Posso cambiare questo acquisto?», chiesto dal cliente.
     *
     * A evento come la richiesta: porta con sé l'esito del simulatore, ma la
     * risposta al cliente la dà lo studio. Il simulatore non decide, e
     * mostrargli «si può fare» direttamente sarebbe una decisione presa da una
     * funzione.
     */
    case VariationQuestion = 'variation_question';

    /*
     * Il cliente dice di aver ricevuto una PEC dall'ente.
     *
     * A evento: il termine per rispondere decorre dalla ricezione, e se la PEC
     * è arrivata al cliente lo studio lo sa solo da qui.
     */
    case ClientReportedPec = 'client_reported_pec';

    /*
     * Una fattura caricata dall'impresa con righe da abbinare (§5.3).
     *
     * A evento: le proposte - dell'impresa e del riconoscimento a parole
     * chiave - non valgono finché il personale non le conferma, e senza un
     * avviso la coda si riempirebbe senza che nessuno lo sappia.
     */
    case ClientUploadToMatch = 'client_upload_to_match';

    /*
     * Il cliente ha aggiornato i dati della sua azienda.
     *
     * A evento: restano una proposta finché lo studio non li conferma.
     */
    case ClientProfileProposed = 'client_profile_proposed';

    public function label(): string
    {
        return match ($this) {
            self::DocumentExpiring => 'Documento in scadenza',
            self::DocumentExpired => 'Documento scaduto',
            self::DocumentRequestOverdue => 'Documento richiesto e non arrivato',
            self::IdentityDocumentExpiring => 'Documento d\'identita\' in scadenza',
            self::IdentityDocumentExpired => 'Documento d\'identita\' scaduto',
            self::ApplicationDeadline => 'Scadenza di pratica',
            self::ProgramWindowClosing => 'Sportello in chiusura',
            self::ProgramDeadlineUnverified => 'Scadenza del bando da verificare',
            self::ProgramPhaseToConfigure => 'Documenti del bando da configurare',
            self::ProgramsToValidate => 'Bandi da validare',
            self::DocumentsToRecognize => 'Documenti da riconoscere',
            self::ProgramReopening => 'Possibile riapertura',
            self::ProgramSourceDiffers => 'Novità sulle fonti del bando',
            self::StaleApplication => 'Pratica ferma',
            self::MissingMandatoryDocuments => 'Documenti obbligatori mancanti',
            self::GrantRuleViolated => 'Regola del bando non rispettata',
            self::DeMinimisNearCeiling => 'Plafond de minimis quasi esaurito',
            self::DeMinimisExceeded => 'Plafond de minimis superato',
            self::UnpaidInvoice => 'Fattura non pagata',
            self::InvoiceCodes => 'CUP o CIG in fattura da controllare',
            self::PaymentWithoutGrantReference => 'Pagamento senza riferimento al bando',
            self::ExpenseWithoutCategory => 'Spesa senza capitolo',
            self::SiteTitleShorterThanRetention => 'Sede non coperta per il vincolo',
            self::PaperIdentityCardDeadline => "Carta d'identita' cartacea da sostituire",
            self::SuspendedPayments => 'Pagamenti sospesi',
            self::IntegrationRequestDue => 'Integrazione da inviare',
            self::CommunicationReplyDue => 'Risposta da dare',
            self::LeaseInstalmentOverdue => 'Canone di leasing scaduto',
            self::DocumentRejected => 'Documento rifiutato',
            self::PlanVariantCreated => 'Variante al piano',
            self::ClientRequest => 'Richiesta del cliente',
            self::VariationQuestion => 'Domanda su una variazione',
            self::ClientReportedPec => 'PEC ricevuta dal cliente',
            self::ClientUploadToMatch => 'Fattura del cliente da abbinare',
            self::ClientProfileProposed => 'Dati aziendali da confermare',
            self::WorkAssigned => 'Lavorazione assegnata',
        };
    }

    /**
     * Gli avvisi che il comando giornaliero rigenera.
     *
     * Quelli a evento restano fuori: rigenerarli li duplicherebbe, perché
     * l'evento che li ha creati non si ripete.
     *
     * @return array<int, self>
     */
    public static function scheduled(): array
    {
        return [
            self::DocumentExpiring,
            self::DocumentExpired,
            self::IdentityDocumentExpiring,
            self::IdentityDocumentExpired,
            self::DocumentRequestOverdue,
            self::ApplicationDeadline,
            self::ProgramWindowClosing,
            self::ProgramDeadlineUnverified,
            self::ProgramPhaseToConfigure,
            self::ProgramsToValidate,
            self::DocumentsToRecognize,
            self::ProgramReopening,
            self::ProgramSourceDiffers,
            self::StaleApplication,
            self::MissingMandatoryDocuments,
            self::GrantRuleViolated,
            self::DeMinimisNearCeiling,
            self::DeMinimisExceeded,
            self::UnpaidInvoice,
            self::InvoiceCodes,
            self::PaymentWithoutGrantReference,
            self::ExpenseWithoutCategory,
            self::SiteTitleShorterThanRetention,
            self::PaperIdentityCardDeadline,
            self::SuspendedPayments,
            self::LeaseInstalmentOverdue,
            self::IntegrationRequestDue,
            self::CommunicationReplyDue,
        ];
    }

    public function isScheduled(): bool
    {
        return in_array($this, self::scheduled(), true);
    }

    /**
     * Severità predefinita del tipo.
     *
     * Un documento già scaduto non è un avviso informativo: è un requisito
     * che non si può soddisfare finché non arriva un documento nuovo.
     */
    public function defaultSeverity(): RuleSeverity
    {
        return match ($this) {
            self::DocumentExpired,
            self::DeMinimisExceeded,
            self::GrantRuleViolated => RuleSeverity::Blocking,

            /*
             * Il documento d'identita' scaduto e' BLOCCANTE come gli altri
             * documenti scaduti: senza, la domanda non si presenta. Quello in
             * scadenza e' un avviso, perche' c'e' ancora tempo per rifarlo -
             * ed e' proprio per avere quel tempo che lo si segnala.
             */
            self::IdentityDocumentExpired => RuleSeverity::Blocking,

            self::IdentityDocumentExpiring,

            /*
             * Avviso e non bloccante, di proposito.
             *
             * Il titolo c'e' e la domanda si presenta: quello che manca e' la
             * copertura FUTURA, e si risolve con una proroga o un contratto
             * nuovo. Bloccare la pratica fermerebbe un lavoro che si puo'
             * fare; tacere lascerebbe scoprire il buco al controllo.
             */
            self::SiteTitleShorterThanRetention,
            self::PaperIdentityCardDeadline,
            self::SuspendedPayments,
            self::LeaseInstalmentOverdue,
            self::IntegrationRequestDue,
            self::CommunicationReplyDue,

            self::DocumentRequestOverdue,
            self::DocumentExpiring,
            self::ApplicationDeadline,
            self::ProgramWindowClosing,
            self::ProgramDeadlineUnverified,
            self::ProgramPhaseToConfigure,
            self::ProgramsToValidate,
            self::DocumentsToRecognize,
            self::ProgramReopening,
            self::ProgramSourceDiffers,
            self::StaleApplication,
            self::MissingMandatoryDocuments,
            self::DeMinimisNearCeiling,
            self::UnpaidInvoice,
            self::InvoiceCodes,
            self::DocumentRejected,
            // Una richiesta del cliente non e' informativa: qualcuno deve
            // risponderle, e un avviso informativo si scorre senza leggerlo.
            self::ClientRequest,
            self::VariationQuestion,
            self::ClientProfileProposed,
            self::ClientUploadToMatch => RuleSeverity::Warning,

            // Una PEC con un termine che decorre già: non si scorre.
            self::ClientReportedPec => RuleSeverity::Blocking,

            self::PaymentWithoutGrantReference,
            self::ExpenseWithoutCategory,
            self::PlanVariantCreated,
            // Un'assegnazione è un'informazione: «questo è tuo». Non blocca
            // niente e non ha una scadenza propria.
            self::WorkAssigned => RuleSeverity::Info,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
