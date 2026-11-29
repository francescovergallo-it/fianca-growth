<?php

namespace Tests\Feature\Radar;

use App\Services\Radar\ItalianDates;
use App\Services\Radar\RadarEnricher;
use App\Services\Radar\RadarFilter;
use App\Services\Radar\RadarScoring;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Le regole del radar, riportate da radar-bandi (Python).
 *
 * Il 29/11/2026 la versione PHP è stata confrontata con quella Python sui
 * 56 avvisi del database del radar più cinque casi limite: stessi temi,
 * punteggi, stati, categorie, scarti e scadenze. Questi test tengono fermi
 * i casi che spiegano il perché delle regole.
 */
class RadarRulesTest extends TestCase
{
    private CarbonImmutable $oggi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->oggi = CarbonImmutable::parse('2026-11-29');
    }

    // ------------------------------------------------------------------
    // Date
    // ------------------------------------------------------------------

    public function test_le_date_si_riconoscono_nei_formati_della_pa(): void
    {
        $this->assertSame('2026-11-15', ItalianDates::normalize('15/11/2026'));
        $this->assertSame('2026-11-15', ItalianDates::normalize('15 novembre 2026'));
        $this->assertSame('2026-09-03', ItalianDates::normalize('3 settembre 2026'));
        $this->assertSame('2026-11-15', ItalianDates::normalize('2026-11-15T09:30:00'));
        $this->assertSame('2026-10-17', ItalianDates::normalize('Sat, 17 Oct 2026 08:00:00 GMT'));
        $this->assertNull(ItalianDates::normalize('31/02/2026'));
    }

    public function test_la_scadenza_e_la_data_dopo_la_parola_spia(): void
    {
        $testo = 'Pubblicato il 10/12/2026. Le domande vanno presentate entro le ore 12:00 del 30 gennaio 2027. '
            .'Graduatoria prevista il 15 marzo 2027.';

        // Non l'ultima data citata (la graduatoria): quella dopo «entro».
        $this->assertSame('2027-01-30', ItalianDates::extractDeadline($testo, $this->oggi));
    }

    public function test_senza_spie_la_scadenza_e_l_ultima_data_futura(): void
    {
        $this->assertSame(
            '2027-03-01',
            ItalianDates::extractDeadline('Finestra dal 01/12/2026 al 01/03/2027.', $this->oggi)
        );
        $this->assertNull(ItalianDates::extractDeadline('Chiuso il 10/10/2026.', $this->oggi));
    }

    // ------------------------------------------------------------------
    // Filtro
    // ------------------------------------------------------------------

    public function test_un_avviso_passa_e_una_notizia_no(): void
    {
        $this->assertNull(RadarFilter::rejectionReason('Avviso pubblico n. 6/2026 - contributi alle imprese', today: $this->oggi));
        $this->assertSame('notizia o evento', RadarFilter::rejectionReason('Al via il bando da 7,9 milioni per le PMI', today: $this->oggi));
        $this->assertSame('notizia o evento', RadarFilter::rejectionReason('Webinar sul nuovo bando Puglia', today: $this->oggi));
    }

    public function test_gli_appalti_non_sono_aiuti_alle_imprese(): void
    {
        $this->assertSame(
            'appalto o atto amministrativo, non un aiuto alle imprese',
            RadarFilter::rejectionReason('Gara d\'appalto per il servizio mensa CIG 123', today: $this->oggi)
        );
    }

    public function test_un_titolo_che_cita_un_anno_vecchio_e_scartato(): void
    {
        $this->assertSame(
            'avviso vecchio: il titolo cita il 2019',
            RadarFilter::rejectionReason('Bando per la digitalizzazione delle PMI di Taranto 2019', today: $this->oggi)
        );
    }

    /**
     * Su un flusso di notizie il titolo deve APRIRE come avviso: «Approvato
     * l'Avviso ...» è cronaca su un avviso pubblicato altrove.
     */
    public function test_sul_flusso_di_notizie_il_titolo_deve_aprire_come_avviso(): void
    {
        $this->assertNotNull(RadarFilter::rejectionReason('Approvato l\'Avviso per il welfare aziendale', newsFeed: true, today: $this->oggi));
        $this->assertNull(RadarFilter::rejectionReason('Avviso per il welfare aziendale delle imprese', newsFeed: true, today: $this->oggi));
    }

    public function test_un_catalogo_di_soli_bandi_non_chiede_la_prova_positiva(): void
    {
        $this->assertSame(
            'il titolo non dichiara di essere un avviso',
            RadarFilter::rejectionReason('Investimenti sostenibili 4.0', today: $this->oggi)
        );
        $this->assertNull(RadarFilter::rejectionReason('Investimenti sostenibili 4.0', onlyCalls: true, today: $this->oggi));
    }

    public function test_vecchio_e_senza_scadenza_futura_e_scartato(): void
    {
        $this->assertNotNull(RadarFilter::rejectionReason('Bando contributi alle imprese', publishedOn: '2025-12-01', today: $this->oggi));
        // La scadenza futura lo tiene in vita.
        $this->assertNull(RadarFilter::rejectionReason('Bando contributi alle imprese', publishedOn: '2025-12-01', deadlineOn: '2027-01-31', today: $this->oggi));
    }

    // ------------------------------------------------------------------
    // Punteggio, stato, categoria
    // ------------------------------------------------------------------

    public function test_un_bando_per_macchinari_a_taranto_ha_un_punteggio_alto(): void
    {
        $esito = RadarScoring::classify(
            'Avviso MiniPIA: contributi alle PMI per macchinari e impianti produttivi',
            'Investimenti produttivi nella provincia di Taranto, sportello aperto.'
        );

        $this->assertContains('pia-minipia', $esito['themes']);
        $this->assertContains('impianti-macchinari', $esito['themes']);
        $this->assertGreaterThanOrEqual(8.0, $esito['score']);
        $this->assertSame(['territorio-jtf', 'Territorio e JTF Taranto'], RadarScoring::category($esito['themes']));
    }

    public function test_un_concorso_per_personale_va_a_zero(): void
    {
        $this->assertSame(0.0, RadarScoring::classify('Concorso pubblico per esami, 3 posti di istruttore')['score']);
    }

    /**
     * «Sospeso» vince su tutto: una pagina sospesa continua a descrivere
     * l'avviso al presente, e leggerla come aperta manderebbe a preparare
     * una pratica per uno sportello chiuso.
     */
    public function test_sospeso_vince_su_aperto(): void
    {
        $this->assertSame('sospeso', RadarScoring::noticeStatus(
            'Avviso MiniPIA',
            'Avviso pubblico temporaneamente sospeso. Le domande dal 1° marzo, sportello aperto.'
        ));
        $this->assertSame('aperto', RadarScoring::noticeStatus('Avviso', 'Sportello aperto dal 1 dicembre'));
        $this->assertNull(RadarScoring::noticeStatus('Avviso contributi'));
    }

    public function test_le_lettere_accentate_contano_come_lettere(): void
    {
        // «unità produttive»: in PCRE senza (*UCP) la à spezzerebbe la parola.
        $this->assertContains('impianti-macchinari', RadarScoring::classify('Bando per nuove unità produttive')['themes']);
    }

    // ------------------------------------------------------------------
    // Scheda del modello
    // ------------------------------------------------------------------

    public function test_la_scheda_si_legge_anche_dentro_un_blocco_markdown(): void
    {
        $this->assertSame(['e_un_bando' => true], RadarEnricher::parseJson("```json\n{\"e_un_bando\": true}\n```"));
        $this->assertSame(['oggetto' => 'x'], RadarEnricher::parseJson('Ecco la scheda: {"oggetto": "x"} spero vada bene'));
        $this->assertSame('risposta non interpretabile', RadarEnricher::parseJson('niente json')['errore']);
    }
}
