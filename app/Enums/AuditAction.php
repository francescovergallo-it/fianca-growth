<?php

namespace App\Enums;

/**
 * Azioni tracciate in audit_logs.
 *
 * Enum e non stringhe libere: così i filtri della pagina admin si generano
 * da sé e un errore di battitura non crea una categoria fantasma.
 */
enum AuditAction: string
{
    // Autenticazione
    case LoginSucceeded = 'login.succeeded';
    case LoginFailed = 'login.failed';
    case Logout = 'logout';
    case PasswordChanged = 'password.changed';
    case PasswordReset = 'password.reset';
    case PasswordLinkSent = 'password.link_sent';
    case HubUserLinked = 'hub.user_linked';

    // Utenti e ruoli
    case UserCreated = 'user.created';
    case UserUpdated = 'user.updated';
    case UserRoleChanged = 'user.role_changed';
    case UserDeleted = 'user.deleted';
    case UserClientsAssigned = 'user.clients_assigned';

    // Inviti
    case InvitationSent = 'invitation.sent';
    case InvitationAccepted = 'invitation.accepted';
    case InvitationRevoked = 'invitation.revoked';

    // Documenti dei clienti
    case DocumentUploaded = 'document.uploaded';
    case DocumentDownloaded = 'document.downloaded';
    case DocumentDeleted = 'document.deleted';

    // Dati aziendali: il cliente propone, lo studio conferma.
    case ClientProfileProposed = 'client_profile.proposed';
    case ClientProfileReviewed = 'client_profile.reviewed';

    // Catalogo bandi: una percentuale sbagliata qui si propaga su tutte
    // le pratiche collegate, quindi ogni modifica resta tracciata.
    case GrantProgramCreated = 'grant_program.created';

    case GrantProgramEditionCreated = 'grant_program.edition_created';
    case GrantProgramUpdated = 'grant_program.updated';
    case GrantProgramValidated = 'grant_program.validated';
    // Radar bandi: una voce trovata sul web diventa bozza nel catalogo, o si scarta.
    case RadarItemPromoted = 'radar.item_promoted';
    case RadarItemDiscarded = 'radar.item_discarded';
    case GrantProgramDeleted = 'grant_program.deleted';
    case GrantDraftDeleted = 'grant_draft.deleted';
    case GrantFaqChecked = 'grant_faq.checked';
    case GrantFaqRemoved = 'grant_faq.removed';

    // Pratiche di finanza agevolata.
    case GrantApplicationCreated = 'grant_application.created';
    case GrantApplicationUpdated = 'grant_application.updated';
    case GrantApplicationProgramChanged = 'grant_application.program_changed';
    case GrantApplicationStatusChanged = 'grant_application.status_changed';
    case GrantApplicationPhaseOpened = 'grant_application.phase_opened';
    case GrantPhasesConverted = 'grant_program.phases_converted';
    case DocumentTypeCreated = 'document_type.created';
    case GrantRuleOverridden = 'grant_rule.overridden';
    case GrantRuleOverrideRevoked = 'grant_rule.override_revoked';
    case GrantApplicationDeleted = 'grant_application.deleted';

    // Spese e fatture.
    case ExpenseRecorded = 'expense.recorded';
    case ExpenseConfirmed = 'expense.confirmed';
    case ExpenseDiscarded = 'expense.discarded';

    // Rendicontazione
    case GrantReportSubmitted = 'grant_report.submitted';

    // Opportunita'
    case OpportunitySentToClient = 'opportunity.sent_to_client';

    // Export
    case ExportGenerated = 'export.generated';

    // Configurazione
    case SettingsUpdated = 'settings.updated';

    // Testi dell'Area Cliente e decisioni del cliente su di essi.
    case ClientAreaTextPublished = 'client_area_text.published';
    case ClientAreaTextAccepted = 'client_area_text.accepted';
    case ClientAreaTextDeclined = 'client_area_text.declined';
    case ClientAreaPreviewStarted = 'client_area_preview.started';
    case ClientAreaPreviewEnded = 'client_area_preview.ended';

    // Secondo fattore di autenticazione.
    case TwoFactorEnabled = 'two_factor.enabled';
    case TwoFactorDisabled = 'two_factor.disabled';
    case TwoFactorRecoveryUsed = 'two_factor.recovery_used';
    case TwoFactorChallengeFailed = 'two_factor.challenge_failed';

    // Intelligenza artificiale
    case AiRequestSent = 'ai.request_sent';

    /*
     * Integrazioni.
     *
     * Una scheda azienda nata da un import non ha un utente dietro: senza
     * questa riga, in registro comparirebbe dal nulla e nessuno saprebbe da
     * dove viene.
     */
    case ClientImportedFromNotion = 'client.imported_from_notion';

    /*
     * Canale Telegram.
     *
     * Le tre righe stanno tutte in registro perche' aprire un canale su un
     * servizio di terze parti e' un atto di sicurezza: deve essere
     * ricostruibile chi lo ha aperto, quando, e quando e' stato chiuso.
     */
    case TelegramLinkCodeIssued = 'telegram.code_issued';
    case TelegramLinkConfirmed = 'telegram.link_confirmed';
    case TelegramLinkRevoked = 'telegram.link_revoked';
    case TelegramUnknownChat = 'telegram.unknown_chat';

    // Timbro e firma grafica del cliente (§10, usi autorizzati il 27/11/2026).
    case SignatureAssetStored = 'signature.asset_stored';
    case SignatureAssetViewed = 'signature.asset_viewed';
    case SignatureAssetRevoked = 'signature.asset_revoked';
    case SignatureApplied = 'signature.applied';
    case SignaturePermissionChanged = 'signature.permission_changed';

    case GrantValidationPermissionChanged = 'grant_validation.permission_changed';

    public function label(): string
    {
        return match ($this) {
            self::LoginSucceeded => 'Accesso effettuato',
            self::LoginFailed => 'Accesso non riuscito',
            self::Logout => 'Uscita',
            self::PasswordChanged => 'Password cambiata',
            self::PasswordReset => 'Password reimpostata',
            self::PasswordLinkSent => 'Link per la password inviato',
            self::HubUserLinked => 'Utente collegato all\'hub FIANCA',
            self::UserCreated => 'Utente creato',
            self::UserUpdated => 'Utente modificato',
            self::UserRoleChanged => 'Ruolo modificato',
            self::UserDeleted => 'Utente eliminato',
            self::UserClientsAssigned => 'Clienti assegnati',
            self::GrantProgramCreated => 'Bando creato',
            self::GrantProgramEditionCreated => 'Nuova edizione di un bando',
            self::GrantProgramUpdated => 'Bando modificato',
            self::GrantProgramValidated => 'Bando validato',
            self::GrantProgramDeleted => 'Bando eliminato',
            self::GrantDraftDeleted => 'Bozza di progetto eliminata',
            self::GrantFaqChecked => 'Domanda frequente del bando controllata',
            self::GrantFaqRemoved => 'Domanda frequente del bando tolta',
            self::RadarItemPromoted => 'Avviso del radar portato nel catalogo',
            self::RadarItemDiscarded => 'Avviso del radar scartato',
            self::GrantApplicationCreated => 'Pratica creata',
            self::GrantApplicationUpdated => 'Pratica modificata',
            self::GrantApplicationProgramChanged => 'Bando della pratica cambiato',
            self::GrantApplicationStatusChanged => 'Stato pratica modificato',
            self::GrantApplicationPhaseOpened => 'Fase dei documenti aperta',
            self::GrantPhasesConverted => 'Documenti convertiti per fase',
            self::DocumentTypeCreated => 'Tipo di documento aggiunto',
            self::GrantRuleOverridden => 'Blocco del bando superato',
            self::GrantRuleOverrideRevoked => 'Superamento del blocco revocato',
            self::GrantApplicationDeleted => 'Pratica eliminata',
            self::GrantReportSubmitted => 'SAL dichiarato inviato',
            self::OpportunitySentToClient => 'Opportunita inviata al cliente',
            self::ExpenseRecorded => 'Spesa registrata',
            self::ExpenseConfirmed => 'Spesa confermata',
            self::ExpenseDiscarded => 'Spesa scartata',
            self::InvitationSent => 'Invito inviato',
            self::InvitationAccepted => 'Invito accettato',
            self::InvitationRevoked => 'Invito annullato',
            self::DocumentUploaded => 'Documento caricato',
            self::DocumentDownloaded => 'Documento scaricato',
            self::DocumentDeleted => 'Documento eliminato',
            self::ExportGenerated => 'Export generato',
            self::SettingsUpdated => 'Configurazione aggiornata',
            self::ClientAreaTextPublished => 'Testo Area Cliente pubblicato',
            self::ClientAreaTextAccepted => 'Informativa accettata dal cliente',
            self::ClientAreaTextDeclined => 'Informativa rifiutata dal cliente',
            self::ClientAreaPreviewStarted => 'Area Cliente aperta con «Visualizza come cliente»',
            self::ClientAreaPreviewEnded => 'Chiusa la vista «Visualizza come cliente»',
            self::TwoFactorEnabled => 'Secondo fattore attivato',
            self::TwoFactorDisabled => 'Secondo fattore disattivato',
            self::TwoFactorRecoveryUsed => 'Codice di recupero usato',
            self::TwoFactorChallengeFailed => 'Codice del secondo fattore errato',
            self::AiRequestSent => 'Richiesta AI inviata',
            self::ClientImportedFromNotion => 'Azienda importata da Notion',
            self::TelegramLinkCodeIssued => 'Codice Telegram generato',
            self::TelegramLinkConfirmed => 'Canale Telegram collegato',
            self::TelegramLinkRevoked => 'Canale Telegram revocato',
            self::TelegramUnknownChat => 'Messaggio da una chat Telegram non collegata',
            self::SignatureAssetStored => 'Timbro o firma del cliente caricati',
            self::SignatureAssetViewed => 'Timbro o firma del cliente visualizzati',
            self::SignatureAssetRevoked => 'Timbro o firma del cliente revocati',
            self::SignatureApplied => 'Timbro o firma applicati a un modulo',
            self::SignaturePermissionChanged => 'Permesso di uso di timbri e firme cambiato',
            self::GrantValidationPermissionChanged => 'Permesso «Valida bandi» cambiato',
            self::ClientProfileProposed => 'Dati aziendali proposti dal cliente',
            self::ClientProfileReviewed => 'Dati aziendali valutati dallo studio',
        };
    }

    /**
     * Raggruppamento per i filtri della pagina.
     */
    public function category(): string
    {
        return match ($this) {
            self::LoginSucceeded, self::LoginFailed, self::Logout,
            self::PasswordChanged, self::PasswordReset, self::PasswordLinkSent, self::HubUserLinked => 'Accessi',

            self::UserCreated, self::UserUpdated, self::UserRoleChanged,
            self::UserDeleted, self::UserClientsAssigned => 'Utenti',

            self::InvitationSent, self::InvitationAccepted,
            self::InvitationRevoked => 'Inviti',

            self::DocumentUploaded, self::DocumentDownloaded,
            self::DocumentTypeCreated,
            self::DocumentDeleted => 'Documenti',

            self::GrantProgramCreated, self::GrantProgramEditionCreated, self::GrantProgramUpdated,
            self::GrantProgramValidated, self::GrantProgramDeleted, self::GrantDraftDeleted,
            self::GrantFaqChecked, self::GrantFaqRemoved,
            self::GrantPhasesConverted, self::GrantValidationPermissionChanged,
            self::RadarItemPromoted, self::RadarItemDiscarded => 'Catalogo bandi',

            self::GrantApplicationCreated, self::GrantApplicationUpdated,
            self::GrantApplicationProgramChanged,
            self::GrantApplicationStatusChanged,
            self::GrantApplicationPhaseOpened,
            self::GrantRuleOverridden,
            self::GrantRuleOverrideRevoked,
            self::GrantApplicationDeleted => 'Pratiche',

            self::ExpenseRecorded, self::ExpenseConfirmed,
            self::ExpenseDiscarded => 'Spese',

            self::GrantReportSubmitted => 'Rendicontazione',

            self::OpportunitySentToClient => 'Opportunita',

            self::ExportGenerated => 'Export',
            self::SettingsUpdated => 'Configurazione',

            self::ClientAreaTextPublished, self::ClientAreaTextAccepted,
            self::ClientAreaTextDeclined, self::ClientAreaPreviewStarted, self::ClientAreaPreviewEnded => 'Area Cliente',

            self::TwoFactorEnabled, self::TwoFactorDisabled,
            self::TwoFactorRecoveryUsed,
            self::TwoFactorChallengeFailed => 'Accessi',
            self::AiRequestSent => 'AI',
            self::ClientImportedFromNotion => 'Integrazioni',
            self::TelegramLinkCodeIssued, self::TelegramLinkConfirmed,
            self::TelegramLinkRevoked, self::TelegramUnknownChat => 'Accessi',
            self::SignatureAssetStored, self::SignatureAssetViewed, self::SignatureAssetRevoked,
            self::SignatureApplied, self::SignaturePermissionChanged => 'Timbri e firme',
            self::ClientProfileProposed, self::ClientProfileReviewed => 'Dati aziendali',
        };
    }

    /**
     * Azioni che segnalano un possibile problema di sicurezza.
     */
    public function isSecuritySensitive(): bool
    {
        return in_array($this, [
            self::LoginFailed,
            self::UserRoleChanged,
            self::SettingsUpdated,
            self::DocumentDownloaded,
            // Pubblicare un'informativa cambia cio' che i clienti devono
            // accettare: e' un atto che si deve poter ricostruire.
            self::ClientAreaTextPublished,

            /*
             * Il secondo fattore e' sensibile in entrambe le direzioni.
             *
             * Disattivato: qualcuno ha abbassato una difesa, e va saputo chi.
             * Codice di recupero usato: qualcuno e' entrato senza il
             * telefono, che e' legittimo ma e' anche come entra chi ha
             * rubato un foglio di codici.
             * Codice errato ripetuto: e' un tentativo in corso.
             */
            self::TwoFactorDisabled,
            self::TwoFactorRecoveryUsed,
            self::TwoFactorChallengeFailed,

            /*
             * Il canale Telegram in entrambe le direzioni.
             *
             * Collegato: esiste un nuovo modo di leggere i dati, e va saputo
             * da quale telefono. Revocato: qualcuno ha chiuso un accesso, ed
             * e' il fatto che si cerca dopo un telefono perso. Chat non
             * collegata: qualcuno sta scrivendo al bot senza essere
             * autorizzato, che e' esattamente il tentativo da vedere.
             */
            self::TelegramLinkConfirmed,
            self::TelegramLinkRevoked,
            self::TelegramUnknownChat,
        ], true);
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
