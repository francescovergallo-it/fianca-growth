<?php

namespace Tests\Feature\Security;

use App\Services\Invoices\FatturaPaParser;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Le fatture elettroniche si leggono in locale, senza AI: un documento
 * strutturato va interpretato con un parser, non con un modello.
 */
class FatturaPaParserTest extends TestCase
{
    private FatturaPaParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new FatturaPaParser;

        // Nessuna chiamata di rete deve partire da questo servizio.
        Http::preventStrayRequests();
    }

    private function invoiceXml(bool $withNamespace = false): string
    {
        $prefix = $withNamespace ? 'p:' : '';
        $namespace = $withNamespace
            ? ' xmlns:p="http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2"'
            : '';

        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<{$prefix}FatturaElettronica{$namespace} versione="FPR12">
  <FatturaElettronicaHeader>
    <CedentePrestatore>
      <DatiAnagrafici>
        <IdFiscaleIVA>
          <IdPaese>IT</IdPaese>
          <IdCodice>03288020732</IdCodice>
        </IdFiscaleIVA>
        <CodiceFiscale>03288020732</CodiceFiscale>
        <Anagrafica>
          <Denominazione>P.A.N. Srls</Denominazione>
        </Anagrafica>
      </DatiAnagrafici>
    </CedentePrestatore>
  </FatturaElettronicaHeader>
  <FatturaElettronicaBody>
    <DatiGenerali>
      <DatiGeneraliDocumento>
        <TipoDocumento>TD01</TipoDocumento>
        <Divisa>EUR</Divisa>
        <Data>2026-03-15</Data>
        <Numero>2026/42</Numero>
        <ImportoTotaleDocumento>24400.00</ImportoTotaleDocumento>
      </DatiGeneraliDocumento>
    </DatiGenerali>
    <DatiBeniServizi>
      <DettaglioLinee>
        <NumeroLinea>1</NumeroLinea>
        <Descrizione>Consulenza direzionale Metodo 4A</Descrizione>
        <Quantita>1.00</Quantita>
        <PrezzoUnitario>15000.00</PrezzoUnitario>
        <PrezzoTotale>15000.00</PrezzoTotale>
        <AliquotaIVA>22.00</AliquotaIVA>
      </DettaglioLinee>
      <DettaglioLinee>
        <NumeroLinea>2</NumeroLinea>
        <Descrizione>Attivita di comunicazione e marketing</Descrizione>
        <Quantita>1.00</Quantita>
        <PrezzoUnitario>5000.00</PrezzoUnitario>
        <PrezzoTotale>5000.00</PrezzoTotale>
        <AliquotaIVA>22.00</AliquotaIVA>
      </DettaglioLinee>
      <DatiRiepilogo>
        <AliquotaIVA>22.00</AliquotaIVA>
        <ImponibileImporto>20000.00</ImponibileImporto>
        <Imposta>4400.00</Imposta>
      </DatiRiepilogo>
    </DatiBeniServizi>
    <DatiPagamento>
      <DettaglioPagamento>
        <ModalitaPagamento>MP05</ModalitaPagamento>
        <DataScadenzaPagamento>2026-04-15</DataScadenzaPagamento>
        <ImportoPagamento>24400.00</ImportoPagamento>
        <IBAN>IT60X0542811101000000123456</IBAN>
      </DettaglioPagamento>
    </DatiPagamento>
  </FatturaElettronicaBody>
</{$prefix}FatturaElettronica>
XML;
    }

    public function test_legge_fornitore_documento_e_importi(): void
    {
        $invoice = $this->parser->parse($this->invoiceXml());

        $this->assertNotNull($invoice);

        $this->assertSame('P.A.N. Srls', $invoice['supplier']['name']);
        $this->assertSame('IT03288020732', $invoice['supplier']['vat_number']);
        $this->assertSame('03288020732', $invoice['supplier']['fiscal_code']);

        $this->assertSame('TD01', $invoice['document']['type']);
        $this->assertSame('2026/42', $invoice['document']['number']);
        $this->assertSame('2026-03-15', $invoice['document']['date']);
        $this->assertSame(24400.00, $invoice['document']['total']);

        $this->assertSame(20000.00, $invoice['amounts']['taxable']);
        $this->assertSame(4400.00, $invoice['amounts']['vat']);
        $this->assertSame(24400.00, $invoice['amounts']['total']);
    }

    public function test_legge_le_righe_di_dettaglio(): void
    {
        $invoice = $this->parser->parse($this->invoiceXml());

        $this->assertCount(2, $invoice['lines']);

        $this->assertSame('Consulenza direzionale Metodo 4A', $invoice['lines'][0]['description']);
        $this->assertSame(15000.00, $invoice['lines'][0]['total']);
        $this->assertSame(22.00, $invoice['lines'][0]['vat_rate']);

        $this->assertSame('Attivita di comunicazione e marketing', $invoice['lines'][1]['description']);
        $this->assertSame(5000.00, $invoice['lines'][1]['total']);
    }

    public function test_legge_i_pagamenti(): void
    {
        $invoice = $this->parser->parse($this->invoiceXml());

        $this->assertCount(1, $invoice['payments']);
        $this->assertSame('MP05', $invoice['payments'][0]['method']);
        $this->assertSame('2026-04-15', $invoice['payments'][0]['due_date']);
        $this->assertSame(24400.00, $invoice['payments'][0]['amount']);
        $this->assertSame('IT60X0542811101000000123456', $invoice['payments'][0]['iban']);
    }

    public function test_gestisce_il_prefisso_di_namespace(): void
    {
        // Le fatture arrivano con o senza prefisso: il risultato è lo stesso.
        $conPrefisso = $this->parser->parse($this->invoiceXml(withNamespace: true));
        $senzaPrefisso = $this->parser->parse($this->invoiceXml());

        $this->assertNotNull($conPrefisso);
        $this->assertSame($senzaPrefisso['supplier'], $conPrefisso['supplier']);
        $this->assertSame($senzaPrefisso['amounts'], $conPrefisso['amounts']);
    }

    public function test_estrae_l_xml_da_una_busta_p7m(): void
    {
        // Busta binaria con l'XML all'interno: è il caso dei file firmati
        // quando OpenSSL non riesce a sbustarli.
        $envelope = "\x30\x82\x0A\x00".random_bytes(64).$this->invoiceXml().random_bytes(32);

        $invoice = $this->parser->parse($envelope, 'fattura.xml.p7m');

        $this->assertNotNull($invoice);
        $this->assertSame('2026/42', $invoice['document']['number']);
    }

    public function test_un_fornitore_persona_fisica_usa_nome_e_cognome(): void
    {
        $xml = str_replace(
            '<Denominazione>P.A.N. Srls</Denominazione>',
            '<Nome>Mario</Nome><Cognome>Rossi</Cognome>',
            $this->invoiceXml()
        );

        $invoice = $this->parser->parse($xml);

        $this->assertSame('Mario Rossi', $invoice['supplier']['name']);
    }

    public function test_un_contenuto_non_valido_ritorna_null(): void
    {
        $this->assertNull($this->parser->parse('questo non è un XML'));
        $this->assertNull($this->parser->parse(''));
        $this->assertNull($this->parser->parse('<altro><tag>contenuto</tag></altro>'));
    }

    public function test_non_vengono_risolte_entita_esterne(): void
    {
        // Difesa XXE: un'entità che punta a un file locale non deve essere
        // espansa nel risultato.
        $malicious = <<<'XML'
<?xml version="1.0"?>
<!DOCTYPE FatturaElettronica [
  <!ENTITY xxe SYSTEM "file:///etc/passwd">
]>
<FatturaElettronica>
  <FatturaElettronicaHeader>
    <CedentePrestatore>
      <DatiAnagrafici>
        <Anagrafica><Denominazione>&xxe;</Denominazione></Anagrafica>
      </DatiAnagrafici>
    </CedentePrestatore>
  </FatturaElettronicaHeader>
  <FatturaElettronicaBody><DatiGenerali/></FatturaElettronicaBody>
</FatturaElettronica>
XML;

        $invoice = $this->parser->parse($malicious);

        // Il nome del fornitore non deve contenere il file di sistema.
        $name = (string) ($invoice['supplier']['name'] ?? '');
        $this->assertStringNotContainsString('root:', $name);
        $this->assertStringNotContainsString('/bin/', $name);
    }

    public function test_la_lettura_non_richiede_nessuna_chiamata_di_rete(): void
    {
        // preventStrayRequests() in setUp fa fallire il test se partisse
        // una qualunque chiamata HTTP: la lettura è interamente locale.
        $this->parser->parse($this->invoiceXml());

        Http::assertNothingSent();
    }
}
