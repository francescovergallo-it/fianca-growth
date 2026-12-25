<?php

namespace App\Services\Invoices;

use Illuminate\Support\Facades\Log;
use SimpleXMLElement;
use Throwable;

/**
 * Lettura delle fatture elettroniche FatturaPA, interamente in locale.
 *
 * Nessuna AI: una fattura XML è un documento strutturato e leggerlo con un
 * parser è più preciso, più rapido e gratuito. L'AI, se serve, intervien
 * soltanto per suggerire il capitolo di spesa partendo da descrizione e
 * importi, senza dati personali (vedi AiGateway).
 *
 * Gestisce anche i file firmati `.p7m`: il contenuto XML viene estratto
 * dalla busta CAdES.
 */
class FatturaPaParser
{
    /**
     * Legge una fattura da contenuto binario (XML o P7M).
     *
     * @return array<string, mixed>|null
     */
    public function parse(string $content, ?string $filename = null): ?array
    {
        $xml = $this->extractXml($content);

        if ($xml === null || ! $this->isFatturaPa($xml)) {
            Log::warning('[Fattura] Contenuto non riconosciuto come FatturaPA.', [
                'filename' => $filename,
            ]);

            return null;
        }

        try {
            return $this->mapInvoice($xml);
        } catch (Throwable $exception) {
            Log::warning('[Fattura] Struttura inattesa.', [
                'filename' => $filename,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Estrae l'XML dal contenuto, gestendo la busta firmata P7M.
     */
    public function extractXml(string $content): ?SimpleXMLElement
    {
        if ($content === '') {
            return null;
        }

        // Tre tentativi, in ordine di preferenza:
        // 1. il contenuto così com'è (XML puro);
        // 2. sbustamento della firma CAdES con OpenSSL (.p7m);
        // 3. ritaglio del frammento XML dalla busta binaria, quando OpenSSL
        //    non è disponibile o la busta è malformata.
        // Il terzo tentativo va fatto sempre: una busta p7m può contenere
        // l'XML in chiaro dopo un'intestazione binaria, quindi il contenuto
        // "sembra" XML pur non essendo interpretabile così com'è.
        $candidates = [
            $content,
            $this->unwrapP7m($content),
            $this->carveXmlFragment($content),
        ];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || $candidate === '') {
                continue;
            }

            $xml = $this->loadXml($candidate);

            if ($xml !== null) {
                return $xml;
            }
        }

        return null;
    }

    private function loadXml(string $candidate): ?SimpleXMLElement
    {
        if (! str_contains($candidate, '<')) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);

        // LIBXML_NONET: nessuna richiesta di rete durante il parsing.
        // Le entità esterne non vengono comunque espanse: dalla 8.0 il
        // caricamento delle entità è disattivato per default.
        $xml = simplexml_load_string($candidate, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $xml === false ? null : $xml;
    }

    /**
     * Un XML valido non è necessariamente una fattura: senza questo
     * controllo un documento qualunque produrrebbe una struttura di soli
     * valori nulli, che il chiamante interpreterebbe come fattura vuota.
     */
    private function isFatturaPa(SimpleXMLElement $xml): bool
    {
        if (str_contains($xml->getName(), 'FatturaElettronica')) {
            return true;
        }

        return $this->firstNode($xml, 'FatturaElettronicaBody') !== null
            || $this->firstNode($xml, 'FatturaElettronicaHeader') !== null;
    }

    /**
     * Scarta la firma e restituisce il contenuto, usando OpenSSL se presente.
     */
    private function unwrapP7m(string $content): ?string
    {
        if (! function_exists('openssl_pkcs7_verify')) {
            return null;
        }

        $directory = sys_get_temp_dir();
        $input = tempnam($directory, 'p7m_');
        $output = tempnam($directory, 'xml_');

        if ($input === false || $output === false) {
            return null;
        }

        try {
            // OpenSSL vuole il PEM: se il file è DER lo si converte.
            file_put_contents($input, $this->toPem($content));

            // La verifica della firma non è l'obiettivo (NOVERIFY): serve
            // solo estrarre il contenuto incapsulato.
            $verified = @openssl_pkcs7_verify($input, PKCS7_NOVERIFY, '/dev/null', [], '/dev/null', $output);

            if ($verified === false) {
                return null;
            }

            $extracted = (string) file_get_contents($output);

            return $extracted === '' ? null : $extracted;
        } catch (Throwable) {
            return null;
        } finally {
            @unlink($input);
            @unlink($output);
        }
    }

    private function toPem(string $content): string
    {
        if (str_contains(mb_substr($content, 0, 64), '-----BEGIN')) {
            return $content;
        }

        return "-----BEGIN PKCS7-----\n"
            .chunk_split(base64_encode($content), 64, "\n")
            ."-----END PKCS7-----\n";
    }

    /**
     * Ultima risorsa: ritaglia il frammento XML dalla busta binaria.
     * Serve quando OpenSSL non è disponibile o la busta è malformata.
     */
    private function carveXmlFragment(string $content): ?string
    {
        if (preg_match('/<([A-Za-z0-9_]+:)?FatturaElettronica\b.*<\/([A-Za-z0-9_]+:)?FatturaElettronica>/s', $content, $matches) !== 1) {
            return null;
        }

        return $matches[0];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapInvoice(SimpleXMLElement $xml): array
    {
        $header = $this->firstNode($xml, 'FatturaElettronicaHeader');
        $body = $this->firstNode($xml, 'FatturaElettronicaBody');

        $supplier = $header === null ? null : $this->firstNode($header, 'CedentePrestatore');
        $supplierData = $supplier === null ? null : $this->firstNode($supplier, 'DatiAnagrafici');
        $supplierFiscal = $supplierData === null ? null : $this->firstNode($supplierData, 'IdFiscaleIVA');
        $supplierName = $supplierData === null ? null : $this->firstNode($supplierData, 'Anagrafica');

        $general = $body === null ? null : $this->firstNode($body, 'DatiGenerali');
        $document = $general === null ? null : $this->firstNode($general, 'DatiGeneraliDocumento');

        $lines = [];
        $goods = $body === null ? null : $this->firstNode($body, 'DatiBeniServizi');

        if ($goods !== null) {
            foreach ($goods->xpath('.//DettaglioLinee') ?: [] as $line) {
                $lines[] = [
                    'number' => $this->intValue($line, 'NumeroLinea'),
                    'description' => $this->stringValue($line, 'Descrizione'),
                    'quantity' => $this->decimalValue($line, 'Quantita'),
                    'unit_price' => $this->decimalValue($line, 'PrezzoUnitario'),
                    'total' => $this->decimalValue($line, 'PrezzoTotale'),
                    'vat_rate' => $this->decimalValue($line, 'AliquotaIVA'),
                ];
            }
        }

        $taxable = 0.0;
        $vat = 0.0;

        if ($goods !== null) {
            foreach ($goods->xpath('.//DatiRiepilogo') ?: [] as $summary) {
                $taxable += (float) ($this->decimalValue($summary, 'ImponibileImporto') ?? 0);
                $vat += (float) ($this->decimalValue($summary, 'Imposta') ?? 0);
            }
        }

        $payments = [];

        if ($body !== null) {
            foreach ($body->xpath('.//DettaglioPagamento') ?: [] as $payment) {
                $payments[] = [
                    'method' => $this->stringValue($payment, 'ModalitaPagamento'),
                    'due_date' => $this->stringValue($payment, 'DataScadenzaPagamento'),
                    'amount' => $this->decimalValue($payment, 'ImportoPagamento'),
                    'iban' => $this->stringValue($payment, 'IBAN'),
                ];
            }
        }

        return [
            'codes' => [
                'cup' => $body === null ? null : $this->codes($body, 'CodiceCUP', '/\bC\.?U\.?P\b[^A-Z0-9]{0,6}([A-Z]\d{2}[A-Z]\d{11})\b/iu'),
                'cig' => $body === null ? null : $this->codes($body, 'CodiceCIG', '/\bC\.?I\.?G\b[^A-Z0-9]{0,6}([A-Z0-9]{10})\b/iu'),
            ],
            'supplier' => [
                'name' => $this->supplierName($supplierName),
                'vat_number' => $supplierFiscal === null
                    ? null
                    : trim((string) ($this->stringValue($supplierFiscal, 'IdPaese') ?? '')
                        .(string) ($this->stringValue($supplierFiscal, 'IdCodice') ?? '')),
                'fiscal_code' => $supplierData === null ? null : $this->stringValue($supplierData, 'CodiceFiscale'),
            ],
            'document' => [
                'type' => $document === null ? null : $this->stringValue($document, 'TipoDocumento'),
                'number' => $document === null ? null : $this->stringValue($document, 'Numero'),
                'date' => $document === null ? null : $this->stringValue($document, 'Data'),
                'currency' => $document === null ? null : $this->stringValue($document, 'Divisa'),
                'total' => $document === null ? null : $this->decimalValue($document, 'ImportoTotaleDocumento'),
            ],
            'amounts' => [
                'taxable' => round($taxable, 2),
                'vat' => round($vat, 2),
                'total' => round($taxable + $vat, 2),
            ],
            'lines' => $lines,
            'payments' => $payments,
        ];
    }

    /**
     * Un codice nel campo suo o, se il fornitore l'ha messo lì, nella causale o nelle righe.
     */
    private function codes(SimpleXMLElement $body, string $field, string $inText): ?string
    {
        $found = array_map(fn (SimpleXMLElement $node): string => trim((string) $node), $body->xpath(".//*[local-name()='{$field}']") ?: []);

        if (array_filter($found) === []) {
            foreach ($body->xpath(".//*[local-name()='Causale' or local-name()='Descrizione' or local-name()='RiferimentoTesto']") ?: [] as $node) {
                preg_match_all($inText, (string) $node, $matches);
                $found = [...$found, ...$matches[1]];
            }
        }

        $codes = implode(', ', array_unique(array_filter(array_map(mb_strtoupper(...), $found))));

        return $codes === '' ? null : mb_substr($codes, 0, 255);
    }

    private function supplierName(?SimpleXMLElement $anagrafica): ?string
    {
        if ($anagrafica === null) {
            return null;
        }

        $denomination = $this->stringValue($anagrafica, 'Denominazione');

        if (filled($denomination)) {
            return $denomination;
        }

        // Fornitore persona fisica: nome e cognome su campi separati.
        $name = trim(
            (string) ($this->stringValue($anagrafica, 'Nome') ?? '')
            .' '
            .(string) ($this->stringValue($anagrafica, 'Cognome') ?? '')
        );

        return $name === '' ? null : $name;
    }

    private function firstNode(SimpleXMLElement $node, string $name): ?SimpleXMLElement
    {
        // Le fatture arrivano con o senza prefisso di namespace: xpath con
        // local-name() le gestisce entrambe.
        $found = $node->xpath(".//*[local-name()='{$name}']");

        return $found === false || $found === [] ? null : $found[0];
    }

    private function stringValue(SimpleXMLElement $node, string $name): ?string
    {
        $found = $this->firstNode($node, $name);

        if ($found === null) {
            return null;
        }

        $value = trim((string) $found);

        return $value === '' ? null : $value;
    }

    private function intValue(SimpleXMLElement $node, string $name): ?int
    {
        $value = $this->stringValue($node, $name);

        return $value === null ? null : (int) $value;
    }

    private function decimalValue(SimpleXMLElement $node, string $name): ?float
    {
        $value = $this->stringValue($node, $name);

        return $value === null ? null : (float) str_replace(',', '.', $value);
    }
}
