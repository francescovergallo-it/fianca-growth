<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

/**
 * Un file Word semplice, senza dipendenze: titoli, paragrafi, elenchi puntati
 * e tabelle. È il contrario di DocxText.
 *
 * Nel testo: una riga che inizia con «- » è un punto di elenco, righe
 * «| a | b |» sono una tabella. I segnaposto «[DA …]» escono evidenziati.
 */
final class DocxWriter
{
    private const W = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';

    private const HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

    /**
     * @param  array<int, array{heading: string, body: string}>  $sections
     * @param  string  $notice  scritto in testa a ogni pagina
     */
    public static function make(string $title, array $sections, string $notice): string
    {
        $body = self::paragraph($title, 'Title');

        foreach ($sections as $section) {
            $body .= self::paragraph($section['heading'], 'Heading1').self::body($section['body']);
        }

        return self::zip([
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                .implode('', array_map(fn (string $part, string $type): string => '<Override PartName="/word/'.$part.'.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.'.$type.'+xml"/>',
                    ['styles', 'numbering', 'header1', 'footer1'], ['styles', 'numbering', 'header', 'footer'])).'</Types>',
            '_rels/.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
            'word/_rels/document.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .implode('', array_map(fn (int $id, string $type, string $target): string => '<Relationship Id="rId'.$id.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/'.$type.'" Target="'.$target.'.xml"/>',
                    [1, 2, 3, 4], ['styles', 'numbering', 'header', 'footer'], ['styles', 'numbering', 'header1', 'footer1'])).'</Relationships>',
            'word/document.xml' => '<w:document '.self::W.' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><w:body>'.$body
                .'<w:sectPr><w:headerReference w:type="default" r:id="rId3"/><w:footerReference w:type="default" r:id="rId4"/><w:pgSz w:w="11906" w:h="16838"/>'
                .'<w:pgMar w:top="1417" w:right="1134" w:bottom="1134" w:left="1134" w:header="708" w:footer="708" w:gutter="0"/></w:sectPr></w:body></w:document>',
            'word/header1.xml' => '<w:hdr '.self::W.'><w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:rPr><w:b/><w:color w:val="B45309"/><w:sz w:val="18"/></w:rPr>'.self::text($notice).'</w:r></w:p></w:hdr>',
            'word/footer1.xml' => '<w:ftr '.self::W.'><w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:fldSimple w:instr=" PAGE "><w:r><w:t>1</w:t></w:r></w:fldSimple></w:p></w:ftr>',
            'word/styles.xml' => '<w:styles '.self::W.'><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri"/><w:sz w:val="22"/><w:lang w:val="it-IT"/></w:rPr></w:rPrDefault>'
                .'<w:pPrDefault><w:pPr><w:spacing w:after="120" w:line="276" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
                .'<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style>'
                .'<w:style w:type="paragraph" w:styleId="Title"><w:name w:val="Title"/><w:basedOn w:val="Normal"/><w:pPr><w:spacing w:after="240"/></w:pPr><w:rPr><w:b/><w:sz w:val="36"/></w:rPr></w:style>'
                .'<w:style w:type="paragraph" w:styleId="Heading1"><w:name w:val="heading 1"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:pPr><w:keepNext/><w:spacing w:before="320" w:after="120"/><w:outlineLvl w:val="0"/></w:pPr><w:rPr><w:b/><w:sz w:val="26"/></w:rPr></w:style></w:styles>',
            'word/numbering.xml' => '<w:numbering '.self::W.'><w:abstractNum w:abstractNumId="0"><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="bullet"/><w:lvlText w:val="•"/><w:lvlJc w:val="left"/><w:pPr><w:ind w:left="567" w:hanging="283"/></w:pPr></w:lvl></w:abstractNum>'
                .'<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num></w:numbering>',
        ]);
    }

    private static function body(string $body): string
    {
        $xml = '';
        $table = [];

        foreach ([...preg_split('/\R/u', $body) ?: [], ''] as $line) {
            $line = trim($line);

            if (str_starts_with($line, '|') && str_ends_with($line, '|') && strlen($line) > 1) {
                $cells = array_map(trim(...), explode('|', substr($line, 1, -1)));

                // La riga «|---|---|» separa l'intestazione: non è contenuto.
                if (preg_match('/^[\s:|-]+$/', $line) !== 1) {
                    $table[] = $cells;
                }

                continue;
            }

            if ($table !== []) {
                $xml .= self::table($table);
                $table = [];
            }

            if ($line !== '') {
                $xml .= preg_match('/^[-•]\s+(.*)$/u', $line, $match) === 1
                    ? self::paragraph($match[1], bullet: true)
                    : self::paragraph($line);
            }
        }

        return $xml;
    }

    /** @param  non-empty-list<array<int, string>>  $rows */
    private static function table(array $rows): string
    {
        $columns = max(array_map(count(...), $rows));
        $width = intdiv(9638, $columns);
        $borders = implode('', array_map(fn (string $side): string => "<w:{$side} w:val=\"single\" w:sz=\"4\" w:color=\"999999\"/>", ['top', 'left', 'bottom', 'right', 'insideH', 'insideV']));
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="9638" w:type="dxa"/><w:tblBorders>'.$borders.'</w:tblBorders></w:tblPr><w:tblGrid>'.str_repeat("<w:gridCol w:w=\"{$width}\"/>", $columns).'</w:tblGrid>';

        foreach ($rows as $index => $cells) {
            $xml .= '<w:tr>';

            foreach (array_pad($cells, $columns, '') as $cell) {
                $xml .= "<w:tc><w:tcPr><w:tcW w:w=\"{$width}\" w:type=\"dxa\"/></w:tcPr>".self::paragraph($cell, bold: $index === 0).'</w:tc>';
            }

            $xml .= '</w:tr>';
        }

        // Due tabelle di seguito, senza un paragrafo in mezzo, Word le unisce.
        return $xml.'</w:tbl><w:p/>';
    }

    private static function paragraph(string $text, ?string $style = null, bool $bullet = false, bool $bold = false): string
    {
        $properties = ($style === null ? '' : "<w:pStyle w:val=\"{$style}\"/>")
            .($bullet ? '<w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr>' : '');
        $runs = '';

        foreach (preg_split('/(\[DA [^\]]*\])/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $format = ($bold ? '<w:b/>' : '').(str_starts_with($part, '[DA ') ? '<w:highlight w:val="yellow"/>' : '');
            $runs .= '<w:r>'.($format === '' ? '' : "<w:rPr>{$format}</w:rPr>").self::text($part).'</w:r>';
        }

        return '<w:p>'.($properties === '' ? '' : "<w:pPr>{$properties}</w:pPr>").$runs.'</w:p>';
    }

    private static function text(string $text): string
    {
        // I caratteri di controllo rendono il file illeggibile per Word.
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', '', $text);

        return '<w:t xml:space="preserve">'.htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</w:t>';
    }

    /** @param  array<string, string>  $parts */
    private static function zip(array $parts): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'docx');

        try {
            $zip = new ZipArchive;

            if ($zip->open($file, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Il file Word non è stato creato. Riprova.');
            }

            foreach ($parts as $name => $xml) {
                $zip->addFromString($name, self::HEAD.$xml);
            }

            $zip->close();

            return (string) file_get_contents($file);
        } finally {
            @unlink($file);
        }
    }
}
