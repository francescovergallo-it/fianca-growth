<?php

namespace Tests\Feature\Radar;

use App\Models\GrantProgram;
use App\Models\RadarItem;
use App\Models\RadarRun;
use App\Models\RadarSourceHealth;
use App\Services\Radar\RadarCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Il giro del radar sulle fonti, con le risposte finte: nessuna chiamata
 * esce dai test.
 */
class RadarCollectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Carbon::setTestNow('2026-11-29 06:40:00');

        config([
            'radar.http.pause_seconds' => 0,
            'radar.http.retries' => 1,
            'radar.min_score' => 2.5,
            'radar.sources' => [
                'gal_prova' => [
                    'name' => 'GAL di prova',
                    'level' => 'gal',
                    'type' => 'wp_json',
                    'url' => 'https://gal.test/wp-json/wp/v2/posts',
                    'active' => true,
                ],
                'feed_prova' => [
                    'name' => 'Camera di commercio (feed)',
                    'level' => 'camerale',
                    'type' => 'rss',
                    'url' => 'https://cciaa.test/rss.xml',
                    'active' => true,
                ],
                'pagina_prova' => [
                    'name' => 'Comune (pagina)',
                    'level' => 'comunale',
                    'type' => 'html_auto',
                    'url' => 'https://comune.test/bandi',
                    'active' => true,
                ],
                'spenta' => [
                    'name' => 'Fonte spenta',
                    'level' => 'nazionale',
                    'type' => 'rss',
                    'url' => 'https://spenta.test/rss.xml',
                    'active' => false,
                ],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Il titolo che il GAL pubblica: si cambia fra un giro e l'altro. */
    private string $wpTitle = 'Avviso MiniPIA: contributi alle PMI per macchinari';

    private function fakeSources(): void
    {
        Http::fake([
            'spenta.test/*' => Http::response('<rss version="2.0"><channel></channel></rss>'),
            'gal.test/*' => fn () => Http::response([
                [
                    'title' => ['rendered' => $this->wpTitle],
                    'excerpt' => ['rendered' => '<p>Investimenti produttivi a Taranto. Domande entro il 31/01/2027.</p>'],
                    'content' => ['rendered' => '<p>Contributi alle imprese per impianti produttivi a Taranto.</p><p>Domande entro il 31/01/2027.</p>'],
                    'link' => 'https://gal.test/avviso-minipia/',
                    'date' => '2026-11-20T10:00:00',
                ],
                [
                    // Cronaca: scartata dal filtro, mai in coda.
                    'title' => ['rendered' => 'Al via il bando da 7,9 milioni per le imprese'],
                    'excerpt' => ['rendered' => ''],
                    'content' => ['rendered' => ''],
                    'link' => 'https://gal.test/notizia/',
                    'date' => '2026-11-21T10:00:00',
                ],
            ]),
            'cciaa.test/*' => Http::response(<<<'XML'
                <?xml version="1.0" encoding="UTF-8"?>
                <rss version="2.0"><channel><title>CCIAA</title>
                <item>
                  <title>Bando voucher digitali per le imprese della provincia di Taranto</title>
                  <link>https://cciaa.test/voucher-digitali</link>
                  <description><![CDATA[<p>Contributi alle PMI per la digitalizzazione. Scadenza 15 febbraio 2027.</p>]]></description>
                  <pubDate>Fri, 27 Nov 2026 09:00:00 GMT</pubDate>
                </item>
                </channel></rss>
                XML, 200, ['Content-Type' => 'application/rss+xml']),
            'comune.test/*' => Http::response(<<<'HTML'
                <html><body>
                  <nav><a href="/privacy">Privacy e cookie policy del sito</a></nav>
                  <ul>
                    <li><a href="/avvisi/efficienza">Avviso contributi per l'efficienza energetica delle imprese</a> scadenza 28/02/2027</li>
                    <li><a href="/news/festa">Festa patronale: il programma completo</a></li>
                  </ul>
                </body></html>
                HTML),
        ]);
    }

    public function test_il_primo_giro_mette_in_coda_solo_gli_avvisi(): void
    {
        $this->fakeSources();

        $esito = app(RadarCollector::class)->collect();

        $this->assertSame(3, $esito['counts']['sources_ok']);
        $this->assertSame(3, $esito['counts']['new']);
        $this->assertSame(3, RadarItem::query()->count());

        $minipia = RadarItem::query()->where('url', 'https://gal.test/avviso-minipia/')->firstOrFail();
        $this->assertSame(RadarItem::STATUS_NEW, $minipia->status);
        $this->assertSame('2027-01-31', $minipia->deadline_on?->toDateString());
        $this->assertSame('2026-11-20', $minipia->published_on?->toDateString());
        $this->assertContains('pia-minipia', $minipia->themes);
        $this->assertSame('territorio-jtf', $minipia->category);
        $this->assertSame('fixed', $minipia->deadline_type?->value);

        $feed = RadarItem::query()->where('source_key', 'feed_prova')->firstOrFail();
        $this->assertSame('2027-02-15', $feed->deadline_on?->toDateString());

        $pagina = RadarItem::query()->where('source_key', 'pagina_prova')->firstOrFail();
        $this->assertSame('https://comune.test/avvisi/efficienza', $pagina->url);
        $this->assertSame($pagina->deadline_on === null ? 'unknown' : 'fixed', $pagina->deadline_type?->value);

        // La notizia non entra; la fonte spenta non si interroga.
        $this->assertFalse(RadarItem::query()->where('url', 'https://gal.test/notizia/')->exists());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'spenta.test'));

        $run = RadarRun::query()->sole();
        $this->assertSame(3, $run->new_items);
        $this->assertSame(0, $run->sources_failed);
    }

    public function test_al_secondo_giro_un_avviso_uguale_non_cambia(): void
    {
        $this->fakeSources();
        app(RadarCollector::class)->collect();

        $esito = app(RadarCollector::class)->collect();

        $this->assertSame(0, $esito['counts']['new']);
        $this->assertSame(3, $esito['counts']['unchanged']);
        $this->assertSame(3, RadarItem::query()->count());
    }

    /**
     * Una proroga cambia il testo: chi l'aveva già visto lo deve riguardare.
     */
    public function test_un_avviso_gia_visto_che_cambia_torna_in_coda_come_aggiornato(): void
    {
        $this->fakeSources();
        app(RadarCollector::class)->collect();

        $voce = RadarItem::query()->where('source_key', 'gal_prova')->firstOrFail();
        $voce->forceFill(['status' => RadarItem::STATUS_SEEN])->save();

        // Stessa URL, titolo con la proroga.
        $this->wpTitle = 'Avviso MiniPIA: contributi alle PMI per macchinari - proroga dei termini';

        $esito = app(RadarCollector::class)->collect();

        $this->assertSame(1, $esito['counts']['updated']);
        $voce->refresh();
        $this->assertSame(RadarItem::STATUS_UPDATED, $voce->status);
        $this->assertSame('prorogato', $voce->notice_status);
    }

    public function test_uno_scartato_che_cambia_resta_scartato(): void
    {
        $this->fakeSources();
        app(RadarCollector::class)->collect();

        $voce = RadarItem::query()->where('source_key', 'gal_prova')->firstOrFail();
        $voce->forceFill(['status' => RadarItem::STATUS_DISCARDED])->save();

        $this->wpTitle = 'Avviso MiniPIA: contributi alle PMI per macchinari - rettifica';
        app(RadarCollector::class)->collect();

        $this->assertSame(RadarItem::STATUS_DISCARDED, $voce->fresh()?->status);
    }

    public function test_il_giorno_dopo_la_scadenza_la_data_non_si_perde(): void
    {
        $this->fakeSources();
        app(RadarCollector::class)->collect();

        Carbon::setTestNow('2027-02-01 06:40');
        app(RadarCollector::class)->collect();

        $voce = RadarItem::query()->where('url', 'https://gal.test/avviso-minipia/')->sole();
        $this->assertSame('2027-01-31', $voce->deadline_on?->toDateString());
        $this->assertSame(RadarItem::STATUS_EXPIRED, $voce->status);
        $this->assertFalse(RadarItem::query()->deadlineToCheck()->whereKey($voce->id)->exists());
    }

    public function test_una_fonte_che_non_risponde_non_cambia_lo_stato_di_un_bando(): void
    {
        $this->fakeSources();
        app(RadarCollector::class)->collect();
        $voce = RadarItem::query()->where('source_key', 'feed_prova')->firstOrFail();
        $bando = GrantProgram::factory()->create(['radar_item_id' => $voce->id]);
        $prima = [$bando->fresh()?->getAttributes(), $voce->notice_status, $voce->deadline_on];

        Http::swap(new HttpFactory);
        Http::fake(['*' => Http::response('errore', 500)]);
        $esito = app(RadarCollector::class)->collect();

        $this->assertSame(0, $esito['counts']['sources_ok']);
        $voce->refresh();
        $this->assertEquals($prima, [$bando->fresh()?->getAttributes(), $voce->notice_status, $voce->deadline_on]);
    }

    public function test_una_fonte_che_non_risponde_non_ferma_il_giro(): void
    {
        Http::fake([
            'cciaa.test/*' => Http::response('errore', 500),
            'gal.test/*' => Http::response([]),
            'comune.test/*' => Http::response('<html><body><li><a href="/a">Bando contributi alle imprese artigiane del comune</a></li></body></html>'),
        ]);

        $esito = app(RadarCollector::class)->collect();
        app(RadarCollector::class)->collect();
        app(RadarCollector::class)->collect();

        $this->assertSame(1, $esito['counts']['sources_failed']);
        $this->assertStringStartsWith('KO: HTTP 500', $esito['detail']['feed_prova']);

        $salute = RadarSourceHealth::query()->where('source_key', 'feed_prova')->sole();
        $this->assertSame(3, $salute->consecutive_failures);
        $this->assertSame(0, RadarSourceHealth::query()->where('source_key', 'gal_prova')->sole()->consecutive_failures);
    }

    public function test_le_voci_in_coda_con_la_scadenza_passata_escono(): void
    {
        $passata = RadarItem::query()->create([
            'uid' => 'vecchia', 'source_key' => 'x', 'title' => 'Bando ormai chiuso', 'url' => 'https://x.test/a',
            'deadline_on' => '2026-11-01', 'status' => RadarItem::STATUS_NEW,
        ]);
        $promossa = RadarItem::query()->create([
            'uid' => 'promossa', 'source_key' => 'x', 'title' => 'Bando nel catalogo', 'url' => 'https://x.test/b',
            'deadline_on' => '2026-11-01', 'status' => RadarItem::STATUS_PROMOTED,
        ]);

        Http::fake(['*' => Http::response([])]);
        config(['radar.sources' => ['gal_prova' => ['name' => 'GAL', 'type' => 'wp_json', 'url' => 'https://gal.test/wp-json/wp/v2/posts']]]);

        $esito = app(RadarCollector::class)->collect();

        $this->assertSame(1, $esito['counts']['expired']);
        $this->assertSame(RadarItem::STATUS_EXPIRED, $passata->fresh()?->status);
        // Un promosso non è in coda: il suo stato non si tocca.
        $this->assertSame(RadarItem::STATUS_PROMOTED, $promossa->fresh()?->status);
    }

    public function test_la_prova_di_una_fonte_non_salva_niente(): void
    {
        $this->fakeSources();

        $esito = app(RadarCollector::class)->collect('spenta', dryRun: true);

        // Anche spenta, la fonte si prova: è il modo per decidere se accenderla.
        Http::assertSent(fn ($request) => str_contains($request->url(), 'spenta.test'));
        $this->assertSame(0, RadarItem::query()->count());
        $this->assertSame(0, RadarRun::query()->count());
        $this->assertSame(0, RadarSourceHealth::query()->count());
        $this->assertNull($esito['run']);
    }

    public function test_il_comando_gira_senza_modello(): void
    {
        $this->fakeSources();

        $this->artisan('fianca:radar-collect', ['--without-ai' => true])
            ->expectsOutputToContain('3 nuove')
            ->assertSuccessful();
    }

    public function test_l_identita_di_un_avviso_e_la_stessa_di_radar_bandi(): void
    {
        // Stesso calcolo del Python: sha1 dell'URL senza query e senza «/» finale.
        $this->assertSame(
            substr(sha1('https://gal.test/avviso'), 0, 16),
            RadarCollector::uid('gal', 'Titolo', 'https://gal.test/avviso/?utm=1')
        );
    }
}
