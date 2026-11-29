<?php

namespace App\Services\Radar;

use Carbon\CarbonImmutable;

/**
 * Lo scarto a monte: cosa non è un bando e non deve entrare nella coda.
 *
 * Il punteggio ordina i bandi fra loro, ma non distingue un bando da una
 * notizia che parla di bandi: le parole sono le stesse. Quella distinzione
 * va fatta prima, in tre passi:
 *
 *  1. scarti netti    indirizzi web, immagini, voci di menu, frammenti;
 *  2. non è un aiuto  gare d'appalto, albo fornitori, atti di protocollo;
 *  3. prova positiva  il titolo deve dichiarare di essere un avviso.
 *
 * Il terzo è il filtro vero. Una notizia dice «al via il bando da 7,9
 * milioni»; un avviso dice «Avviso pubblico ...»: il primo racconta, il
 * secondo convoca. Le fonti che pubblicano SOLO bandi sono esentate dalla
 * prova positiva: lì il titolo è il nome della misura.
 *
 * Riportato da radar-bandi (radar/filtro.py), stesse regole.
 */
class RadarFilter
{
    private const URL_AS_TITLE = '/(*UCP)^\s*https?:\/\//iu';

    private const FILE_OR_IMAGE = '/(*UCP)(\.(png|jpe?g|gif|svg|webp|ico|css|js|zip)\b'
        .'|^\s*(social[\s\-]?card|card\b)'
        .'|\bsocial[\s\-]?card\b'
        .'|^procedura[\s\-]*\d+(\.\d+)*[\s\-]'
        .'|\bper avvisi\s*$)/iu';

    private const NAVIGATION = '/(*UCP)^\s*(finanziamenti e servizi|bandi di gara e contratti|bandi e avvisi|'
        .'avvisi e bandi|aggiornamenti e avvisi|vai alla sezione\b.*|'
        .'amministrazione trasparente|albo (pretorio|fornitori)|avviso albo fornitori|'
        .'home|notizie|news|eventi|contatti|chi siamo|privacy|cookie|modulistica|'
        .'documenti|archivio|link utili|area riservata|graduatorie|avviso pubblico|'
        .'avvisi e atti di notifica|atti di notifica|'
        .'avviso di manifestazione di interesse|manifestazione di interesse|'
        .'richiesta contributi|just transition fund[\s\-–]*avvisi per la provincia di taranto)\s*$/iu';

    /** Frammento di tabella: nel titolo sono finiti codici colore. */
    private const FRAGMENT = '/(*UCP)\b[0-9A-F]{6}\b.*\b[0-9A-F]{6}\b/u';

    /** Appalti e atti amministrativi: avvisi, ma non aiuti alle imprese. */
    private const NOT_AID = '/(*UCP)(bando di gara|gara d\W*appalto|appalto aggiudicato|avvenuta stipula'
        .'|albo fornitori|procedura (aperta|negoziata|ristretta)|\bCIG\b'
        .'|determina a contrarre|capitolato|aggiudicazione|apertura plichi'
        .'|^prot\.?\s*\d+|comunicazione (ufficiale |)?(proroga|apertura plichi)'
        .'|affidamento (diretto|del servizio)|indagine di mercato'
        .'|^avviso esito\b|\bavviso di esito\b|^esito\b|\bavviso avvio\b'
        .'|\belenco (regionale |)degli operatori\b|iscrizione nell.elenco\b)/iu';

    /**
     * Cronaca: scartata anche quando nomina un bando vero. L'avviso stesso
     * arriva dalla fonte ufficiale, con scadenza e testo.
     */
    private const NEWS = '/(*UCP)(\bnewsletter\b|\bwebinar\b|\bintervista\b|\bconvegno\b|\bseminario\b'
        .'|\bworkshop\b|\broad\s?show\b|\bconferenza stampa\b|\bcomitato di sorveglianza\b'
        .'|\bassemblea\b|\binsediamento\b|\bneoelett\w+|\beletto presidente\b|\bnomina\b'
        .'|\bauguri\b|\bbuone feste\b|\bin ricordo di\b|\bcerimonia\b|\bpremiazione\b'
        .'|^la presentazione\b|\bla presentazione a\b'
        .'|presentazione a (lecce|bari|foggia|brindisi|taranto|roma)'
        .'|^conclus[io]\b|si (e|è)\s+(concluso|svolto|tenuto)|si terr(a|à)\b'
        .'|\bal via\b|\bfirmato (il )?protocollo\b|\bvisita (del|della)\b'
        .'|\bstanziat\w+|\bapprovata la scheda\b|\blancia\b|\blanciat\w+'
        .'|\battivo l\W*avviso\b|\bparte il bando\b|\bnuove risorse\b|\bnuovi fondi\b'
        .'|\bpubblicata la scheda\b|\bpubblicato l\W*avviso\b)/iu';

    /** «Cognome: «...»» è la firma di un articolo, mai di un avviso. */
    private const QUOTED_STATEMENT = '/(*UCP)[:,]\s*[«“"]/u';

    /** Il titolo si annuncia come avviso. */
    private const IS_A_CALL = '/(*UCP)(\bavvis[oi]\b|\bband[oi]\b|\bsportell[oi]\b|\bvoucher\b'
        .'|\bcontribut[oi]\b|\bagevolazion\w+|\bincentiv\w+|\bsovvenzion\w+'
        .'|\bfinanziament\w+|\bfondo perduto\b|\bcredito d.imposta\b'
        .'|manifestazione d\w* interesse|domand[ae] di (sostegno|contributo|agevolazione)'
        .'|\bprestit[oi] agevolat\w+|\bmicrocredito\b|\bminibond\b'
        .'|\bprenotazion\w+ (delle )?risorse|\bdotazione finanziaria\b'
        .'|\briapertura\b|\bproroga\b|\bscadenz\w+|\bpresentazione delle domande\b'
        .'|\bselezione di proposte\b|\bcall\b|\bsostegno a\w*\b)/iu';

    /**
     * Su un flusso di notizie non basta che il titolo NOMINI un avviso: deve
     * ESSERE il titolo dell'avviso. «Avviso pubblico n. 6/2026» sì,
     * «Approvato l'Avviso per il welfare aziendale» no.
     */
    private const OPENS_AS_CALL = '/(*UCP)^\s*[«“"\']?\s*'
        .'(avvis[oi]\b|band[oi]\b|sportello\b|voucher\b|manifestazione d\w* interesse\b'
        .'|invito a presentare\b|call for\b|concorso di idee\b)/iu';

    /**
     * Il motivo per cui la voce va buttata, oppure null se passa.
     *
     * @param  bool  $onlyCalls  la fonte pubblica solo avvisi: nessuna prova positiva
     * @param  bool  $newsFeed  la fonte è cronaca: il titolo deve APRIRE come un avviso
     */
    public static function rejectionReason(
        ?string $title,
        bool $onlyCalls = false,
        bool $newsFeed = false,
        ?string $publishedOn = null,
        ?string $deadlineOn = null,
        int $maxYears = 2,
        ?CarbonImmutable $today = null,
    ): ?string {
        $today ??= CarbonImmutable::today();
        $t = trim((string) $title);

        if (mb_strlen($t) < 12) {
            return 'titolo troppo corto per essere un avviso';
        }
        if (preg_match(self::URL_AS_TITLE, $t)) {
            return 'il titolo è un indirizzo web, non un testo';
        }
        if (preg_match(self::FILE_OR_IMAGE, $t)) {
            return 'nome di file o testo alternativo di un\'immagine';
        }
        if (preg_match(self::NAVIGATION, $t)) {
            return 'voce di menu o intestazione di sezione';
        }
        if (preg_match(self::FRAGMENT, $t)) {
            return 'frammento di tabella letto male';
        }
        if (preg_match(self::NOT_AID, $t)) {
            return 'appalto o atto amministrativo, non un aiuto alle imprese';
        }
        if (preg_match(self::NEWS, $t)) {
            return 'notizia o evento';
        }
        if (preg_match(self::QUOTED_STATEMENT, $t)) {
            return 'dichiarazione virgolettata: è un articolo di giornale';
        }

        if (preg_match_all('/\b(19|20)(\d{2})\b/u', $t, $m)) {
            $latest = max(array_map('intval', $m[0]));
            if ($latest < $today->year - $maxYears) {
                return "avviso vecchio: il titolo cita il {$latest}";
            }
        }

        if ($newsFeed && ! preg_match(self::OPENS_AS_CALL, $t)) {
            return 'notizia da un flusso di cronaca: parla di un avviso, non lo è';
        }
        if (! $onlyCalls && ! preg_match(self::IS_A_CALL, $t)) {
            return 'il titolo non dichiara di essere un avviso';
        }
        if (self::tooOld($publishedOn, $deadlineOn, $today)) {
            return "pubblicato il {$publishedOn} e senza scadenza futura";
        }

        return null;
    }

    /**
     * Vecchio e senza scadenza futura: non serve più a nessuno.
     *
     * Una scadenza futura tiene in vita l'avviso per quanto vecchia sia la
     * pubblicazione: è l'assenza di scadenza a rendere dirimente la data.
     */
    private static function tooOld(?string $publishedOn, ?string $deadlineOn, CarbonImmutable $today, int $maxMonths = 10): bool
    {
        if ($deadlineOn !== null && $deadlineOn >= $today->toDateString()) {
            return false;
        }

        if ($publishedOn === null) {
            return false;
        }

        try {
            $published = CarbonImmutable::parse($publishedOn);
        } catch (\Throwable) {
            return false;
        }

        return $published->diffInDays($today) > $maxMonths * 30;
    }
}
