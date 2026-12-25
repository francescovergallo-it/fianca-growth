<?php

namespace Tests\Unit\Services\Radar;

use App\Services\Radar\BandoPdfCollector;
use PHPUnit\Framework\TestCase;

/**
 * La scoperta degli allegati di un avviso: solo parsing, niente rete.
 */
class BandoPdfCollectorTest extends TestCase
{
    private BandoPdfCollector $collector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->collector = new BandoPdfCollector;
    }

    public function test_trova_i_pdf_e_risolve_gli_url(): void
    {
        $html = <<<'HTML'
        <html><body>
            <a href="/media/avviso-reti-taranto.pdf">Avviso pubblico</a>
            <a href="allegati/modulistica.pdf">Modulistica</a>
            <a href="https://cdn.altro.it/liberatoria.pdf">Modello liberatoria fornitori</a>
            <a href="//statico.test/faq.pdf">FAQ aggiornate</a>
            <a href="../archivio/vecchio.pdf">Documento storico</a>
        </body></html>
        HTML;

        $links = $this->collector->findAttachmentLinks($html, 'https://regione.puglia.it/web/bandi/reti-per-taranto');

        $urls = array_column($links, 'url');

        $this->assertContains('https://regione.puglia.it/media/avviso-reti-taranto.pdf', $urls);
        $this->assertContains('https://regione.puglia.it/web/bandi/allegati/modulistica.pdf', $urls);
        $this->assertContains('https://cdn.altro.it/liberatoria.pdf', $urls);
        $this->assertContains('https://statico.test/faq.pdf', $urls);
        $this->assertContains('https://regione.puglia.it/web/archivio/vecchio.pdf', $urls);
    }

    public function test_classifica_gli_allegati(): void
    {
        $html = <<<'HTML'
        <html><body>
            <a href="/a/avviso.pdf">Avviso pubblico PIA Taranto</a>
            <a href="/a/modulo-domanda.pdf">Modulo di domanda</a>
            <a href="/a/lib.pdf">Liberatoria del fornitore</a>
            <a href="/a/faq.pdf">Domande frequenti</a>
            <a href="/a/tabella.pdf">Tabella riepilogativa</a>
        </body></html>
        HTML;

        $byKind = [];
        foreach ($this->collector->findAttachmentLinks($html, 'https://x.it/p') as $link) {
            $byKind[$link['kind']][] = $link['label'];
        }

        $this->assertArrayHasKey('avviso', $byKind);
        $this->assertArrayHasKey('modulistica', $byKind);
        $this->assertArrayHasKey('liberatoria', $byKind);
        $this->assertArrayHasKey('faq', $byKind);
        $this->assertArrayHasKey('allegato', $byKind);
    }

    public function test_un_allegato_numerato_non_e_un_modulo(): void
    {
        $links = $this->collector->findAttachmentLinks(
            '<a href="/1.pdf">Allegato 2</a><a href="/2.pdf">Allegato 4 - Modulistica istanza</a><a href="/3.pdf">Nota informativa</a>', 'https://x.it/p'
        );

        $this->assertSame(['allegato', 'modulistica', 'allegato'], array_column($links, 'kind'));
    }

    public function test_altri_formati_sono_allegati_ma_non_pdf(): void
    {
        $html = <<<'HTML'
        <html><body>
            <a href="/a/avviso.pdf">Avviso</a>
            <a href="/a/modulo.docx">Modulo Word</a>
            <a href="/a/allegati.zip">Allegati compressi</a>
            <a href="/a/firmato.p7m">Decreto firmato</a>
        </body></html>
        HTML;

        $links = $this->collector->findAttachmentLinks($html, 'https://x.it/p');

        $pdf = array_values(array_filter($links, fn ($l) => $l['is_pdf']));
        $altri = array_values(array_filter($links, fn ($l) => ! $l['is_pdf']));

        $this->assertCount(1, $pdf);
        $this->assertCount(3, $altri);
        $this->assertEqualsCanonicalizing(['docx', 'zip', 'p7m'], array_column($altri, 'ext'));
    }

    public function test_salta_link_non_allegati_e_doppioni(): void
    {
        $html = <<<'HTML'
        <html><body>
            <a href="/a/avviso.pdf">Avviso</a>
            <a href="/a/avviso.pdf#pagina2">Stesso avviso, altra ancora</a>
            <a href="/altra-pagina">Vai alla pagina</a>
            <a href="mailto:info@x.it">Scrivici</a>
            <a href="javascript:void(0)">Apri</a>
            <a href="/a/informativa-privacy.pdf">Informativa sulla privacy</a>
        </body></html>
        HTML;

        $links = $this->collector->findAttachmentLinks($html, 'https://x.it/p');

        $this->assertCount(1, $links, 'solo l\'avviso: doppione, pagina, mailto, javascript e privacy fuori');
        $this->assertSame('https://x.it/a/avviso.pdf', $links[0]['url']);
    }

    public function test_estensione_maiuscola_e_query_string(): void
    {
        $html = '<a href="/download?file=avviso.PDF&id=9">Avviso</a><a href="/doc/bando.PDF?v=2">Bando</a>';

        $links = $this->collector->findAttachmentLinks($html, 'https://x.it/p');

        // Il primo ha l'estensione nel query: forse è un file, si scopre
        // scaricandolo. Il secondo ha .PDF nel path, maiuscolo: è un allegato.
        $this->assertSame([false, true], array_column($links, 'certain'));
        $this->assertSame('https://x.it/doc/bando.PDF?v=2', $links[1]['url']);
        $this->assertSame('pdf', $links[1]['ext']);
    }

    public function test_una_rettifica_non_si_confonde_con_l_avviso(): void
    {
        $html = '<a href="/a.pdf">Rettifica dell\'avviso</a><a href="/b.pdf">Proroga termini bando</a>'
            .'<a href="/c.pdf">Modifiche all\'avviso pubblico</a><a href="/d.pdf">Avviso pubblico</a>'
            .'<a href="/allegati/123">Allegato A</a><a href="/documenti/elenco">Contatti</a>';

        $links = $this->collector->findAttachmentLinks($html, 'https://x.it/p');

        $this->assertSame(['rettifica', 'rettifica', 'rettifica', 'avviso', 'allegato'], array_column($links, 'kind'));
    }

    public function test_pagina_senza_allegati(): void
    {
        $html = '<html><body><p>Nessun allegato qui.</p><a href="/altro">Link</a></body></html>';

        $this->assertSame([], $this->collector->findAttachmentLinks($html, 'https://x.it/p'));
    }
}
