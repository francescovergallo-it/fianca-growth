<?php

namespace App\Support;

use App\Services\Ai\Exceptions\AiGatewayException;
use ZipArchive;

/**
 * Il testo di un file DOCX, senza dipendenze.
 *
 * Serve all'AI dall'hub, che accetta solo PDF e immagini: un DOCX è uno zip
 * con il testo in `word/document.xml`. Paragrafi e righe di tabella vanno a
 * capo; tutto il resto (stili, immagini, note a margine) si perde, ed è
 * quello che serve a un modello che deve leggere il contenuto.
 */
final class DocxText
{
    public static function from(string $binario): string
    {
        $file = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($file, $binario);

        try {
            $zip = new ZipArchive;
            if ($zip->open($file) !== true) {
                throw AiGatewayException::hubRejected('il file Word non si apre: salvalo di nuovo in DOCX o in PDF.');
            }

            $xml = (string) $zip->getFromName('word/document.xml');
            $zip->close();
        } finally {
            @unlink($file);
        }

        $xml = preg_replace('#</w:p>|</w:tr>|<w:br\s*/>#', "\n", $xml) ?? $xml;
        $xml = preg_replace('#<w:tab\s*/>#', "\t", $xml) ?? $xml;
        $testo = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $testo));
    }
}
