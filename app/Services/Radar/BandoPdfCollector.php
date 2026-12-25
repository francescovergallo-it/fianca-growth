<?php

namespace App\Services\Radar;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Gli allegati di un avviso: i link ai PDF (e alla modulistica) dentro la
 * pagina di dettaglio.
 *
 * Il radar legge il TESTO della pagina; qui si trovano invece i FILE a cui la
 * pagina rimanda — l'avviso vero, la modulistica, la liberatoria, le FAQ —
 * perché è lì che stanno i dati che la pagina non scrive in chiaro
 * (territorio, regime, ATECO, importi). Questa classe non scarica e non
 * chiama l'AI: trova e classifica i link. Lo scarico e la lettura vengono
 * dopo, così la scoperta si prova da sola.
 */
class BandoPdfCollector
{
    /**
     * Le estensioni che consideriamo allegati di un avviso. Il PDF è quello
     * che il modello sa leggere; gli altri si archiviano soltanto.
     */
    public const ATTACHMENT_EXTENSIONS = [
        'pdf', 'doc', 'docx', 'rtf', 'odt', 'zip', 'p7m', 'xls', 'xlsx',
    ];

    /** Molti portali della PA servono i file da un indirizzo senza estensione. */
    private const DOWNLOAD_PATH = '/(download|allegat|attachment|getfile|bitstream|\/documents?\/)/i';

    private const DOWNLOAD_LABEL = '/(*UCP)(avvis|bando|allegat|rettific|prorog|faq|pdf|determin|decreto|modul)/iu';

    /** Non sono allegati di un bando, anche se finiscono in .pdf. */
    private const SKIP_WORDS = '/(*UCP)(privacy|cookie|informativa\s+sulla\s+privacy|accessibilit|'
        .'amministrazione\s+trasparente|codice\s+di\s+comportamento)/iu';

    /**
     * I link agli allegati trovati nella pagina, assoluti e senza doppioni.
     *
     * `certain` è falso quando l'indirizzo non dice che è un file: lo si scopre
     * scaricandolo, e se non lo è non è un errore.
     *
     * @return array<int, array{url: string, label: string, ext: string, kind: string, is_pdf: bool, certain: bool}>
     */
    public function findAttachmentLinks(string $html, string $pageUrl): array
    {
        $xpath = $this->xpath($html);
        $links = $xpath->query('//a[@href]');

        $seen = [];
        $out = [];

        foreach ($links === false ? [] : $links as $a) {
            if (! $a instanceof DOMElement) {
                continue;
            }

            $href = trim($a->getAttribute('href'));

            if ($href === '' || str_starts_with($href, 'mailto:') || str_starts_with($href, 'javascript:') || str_starts_with($href, '#')) {
                continue;
            }

            $ext = $this->extensionOf($href);
            $certain = in_array($ext, self::ATTACHMENT_EXTENSIONS, true);

            if (! $certain && ! $this->looksLikeDownload($href, $a->textContent)) {
                continue;
            }

            $url = $this->absolutize($pageUrl, $href);
            $key = $this->canonical($url);

            if (isset($seen[$key])) {
                continue;
            }

            $label = $this->clean($a->textContent);
            if ($label === '') {
                $label = $this->fileName($url);
            }

            if (preg_match(self::SKIP_WORDS, $label) || preg_match(self::SKIP_WORDS, $url)) {
                continue;
            }

            $seen[$key] = true;

            $out[] = [
                'url' => $url,
                'label' => mb_substr($label, 0, 300),
                'ext' => $ext,
                'kind' => $this->classify($label, $url),
                'is_pdf' => $ext === 'pdf',
                'certain' => $certain,
            ];
        }

        return $out;
    }

    private function looksLikeDownload(string $href, string $label): bool
    {
        return in_array($this->extensionOf($href), ['', 'php', 'aspx', 'ashx', 'jsp', 'do'], true)
            && preg_match('/^(?!https?:)[a-z][a-z0-9+.\-]*:/i', $href) !== 1
            && preg_match(self::DOWNLOAD_PATH, $href) === 1
            && preg_match(self::DOWNLOAD_LABEL, $label) === 1;
    }

    /**
     * Che tipo di allegato è, da quello che dice il testo del link o il nome
     * del file. Serve a ordinare la cartella e a dare peso alle fonti.
     *
     * «Allegato 2» da solo non è un modulo: spesso è una parte dell'avviso.
     */
    private function classify(string $label, string $url): string
    {
        $hay = mb_strtolower($label.' '.$this->fileName($url));

        return match (true) {
            // Prima di «avviso»: «Rettifica dell'avviso» corregge, non è l'avviso.
            (bool) preg_match('/(*UCP)(rettific|prorog|errata|corrige|modific\w+\s+(all.|dell.|al\s+|del\s+)?(avviso|bando))/u', $hay) => 'rettifica',
            (bool) preg_match('/(*UCP)\b(avviso|bando)\b/u', $hay) => 'avviso',
            (bool) preg_match('/(*UCP)(liberatoria)/u', $hay) => 'liberatoria',
            (bool) preg_match('/(*UCP)\b(faq|domande\s+frequenti)\b/u', $hay) => 'faq',
            (bool) preg_match('/(*UCP)(modulistica|modulo|domanda|modell|fac.?simile|dichiarazione|\bformat\b)/u', $hay) => 'modulistica',
            default => 'allegato',
        };
    }

    /** L'estensione in minuscolo, ignorando query e frammento. */
    private function extensionOf(string $href): string
    {
        $path = (string) parse_url($href, PHP_URL_PATH);

        return mb_strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    private function fileName(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return rawurldecode(pathinfo($path, PATHINFO_BASENAME));
    }

    /** L'URL senza frammento, per riconoscere i doppioni. */
    private function canonical(string $url): string
    {
        return preg_replace('/#.*$/', '', $url) ?? $url;
    }

    /**
     * Da href (anche relativo) a URL assoluto, risolto sulla pagina — non
     * solo sull'origine, perché «allegato.pdf» sta nella cartella della
     * pagina, non nella radice del sito.
     */
    private function absolutize(string $pageUrl, string $href): string
    {
        // Già assoluto (ha uno schema).
        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $href)) {
            return $href;
        }

        $scheme = (string) (parse_url($pageUrl, PHP_URL_SCHEME) ?: 'https');
        $host = (string) parse_url($pageUrl, PHP_URL_HOST);
        $port = parse_url($pageUrl, PHP_URL_PORT);
        $origin = $scheme.'://'.$host.($port !== null ? ':'.$port : '');

        if (str_starts_with($href, '//')) {
            return $scheme.':'.$href;
        }

        if (str_starts_with($href, '/')) {
            return $origin.$this->normalizePath($href);
        }

        // Relativo alla cartella della pagina.
        $pagePath = (string) (parse_url($pageUrl, PHP_URL_PATH) ?: '/');
        $dir = str_contains($pagePath, '/') ? substr($pagePath, 0, strrpos($pagePath, '/') + 1) : '/';

        return $origin.$this->normalizePath($dir.$href);
    }

    /** Scioglie «.» e «..» in un percorso, senza uscire dalla radice. */
    private function normalizePath(string $path): string
    {
        $query = '';
        if (str_contains($path, '?')) {
            [$path, $query] = explode('?', $path, 2);
            $query = '?'.$query;
        }

        $segments = explode('/', $path);
        $stack = [];

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($stack);

                continue;
            }
            $stack[] = $segment;
        }

        return '/'.implode('/', $stack).$query;
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        // Il prefisso dice a libxml che il testo è UTF-8: senza, legge Latin-1.
        $doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($doc);
    }

    private function clean(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
