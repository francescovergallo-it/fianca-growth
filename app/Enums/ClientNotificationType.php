<?php

namespace App\Enums;

/**
 * Tipi di notifica per l'utente cliente.
 *
 * Pochi e grossi, di proposito. Un elenco di venti tipi servirebbe a noi per
 * filtrare e a lui per niente: quello che cambia il comportamento del cliente
 * è una distinzione sola — **devo fare qualcosa o mi stanno informando**.
 *
 * `requiresAction()` è quella distinzione, e decide due cose: l'ordine nel
 * centro notifiche e il riquadro in cui finiscono nel riepilogo email.
 */
enum ClientNotificationType: string
{
    /** Serve un documento, una firma, un pagamento. */
    case AzioneRichiesta = 'azione_richiesta';

    /** Una scadenza che si avvicina. */
    case Scadenza = 'scadenza';

    /** La pratica è cambiata: presentata, ammessa, erogata. */
    case PraticaAggiornata = 'pratica_aggiornata';

    /** Un bando proposto, in attesa di una risposta. */
    case Opportunita = 'opportunita';

    /** Un documento è stato verificato o rifiutato. */
    case EsitoDocumento = 'esito_documento';

    /** Un messaggio scritto da un operatore. */
    case Messaggio = 'messaggio';

    public function label(): string
    {
        return match ($this) {
            self::AzioneRichiesta => 'Serve qualcosa da voi',
            self::Scadenza => 'Scadenza',
            self::PraticaAggiornata => 'Aggiornamento sulla pratica',
            self::Opportunita => 'Bando da valutare',
            self::EsitoDocumento => 'Esito di un documento',
            self::Messaggio => 'Messaggio',
        };
    }

    /**
     * La notifica chiede qualcosa al cliente?
     *
     * Le notifiche che chiedono stanno in cima e aprono il riepilogo. Un
     * cliente che apre la campanella e trova per prima «pratica presentata»
     * non capisce se deve fare qualcosa.
     */
    public function requiresAction(): bool
    {
        return match ($this) {
            self::AzioneRichiesta, self::Scadenza, self::Opportunita => true,
            self::PraticaAggiornata, self::EsitoDocumento, self::Messaggio => false,
        };
    }

    /**
     * Icona, come nome simbolico: la scelta grafica sta nel componente Vue.
     */
    public function icon(): string
    {
        return match ($this) {
            self::AzioneRichiesta => 'upload',
            self::Scadenza => 'clock',
            self::PraticaAggiornata => 'check',
            self::Opportunita => 'star',
            self::EsitoDocumento => 'document',
            self::Messaggio => 'chat',
        };
    }
}
