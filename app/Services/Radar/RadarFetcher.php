<?php

namespace App\Services\Radar;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Symfony\Component\CssSelector\CssSelectorConverter;
use Throwable;

/**
 * La raccolta dalle fonti: quattro strategie, dalla più affidabile alla più
 * grezza.
 *
 *   rss        feed RSS/Atom                 la migliore, quando c'è
 *   wp_json    API REST di WordPress         ottima: molti siti PA e GAL lo sono
 *   html       lista HTML con selettori CSS  buona, si rompe se rifanno il sito
 *   html_auto  euristica sui link            rumorosa, ma non si rompe mai
 *
 * Restituisce le voci grezze, NON filtrate: il filtro e il punteggio sono di
 * RadarCollector. Una fonte che non risponde solleva RadarSourceException.
 *
 * Riportato da radar-bandi (radar/fetchers.py).
 */
class RadarFetcher
{
    /** @var array<string, float> ultima richiesta per host, per la pausa */
    private array $lastRequest = [];

    private const LINK_WORDS = '/(*UCP)(avvis|band|contribut|incentiv|voucher|agevolazion|sportell|manifestazion\s+di\s+interess|'
        .'finanziament|sostegn|credito\s+d.imposta|call\b|misura\b)/iu';

    private const LINK_SKIP = '/(*UCP)(privacy|cookie|accessibilit|mappa\s+del\s+sito|amministrazione\s+trasparente|'
        .'login|accedi|newsletter|contatti|^home$)/iu';

    /**
     * @param  array<string, mixed>  $source  una voce di config('radar.sources')
     * @return array<int, array{title: string, url: string, summary: string, body: string, published_on: ?string, deadline_on: ?string}>
     */
    public function fetch(array $source): array
    {
        $items = match ($source['type'] ?? null) {
            'rss' => $this->fromRss($source),
            'wp_json' => $this->fromWpJson($source),
            'html' => $this->fromHtml($source),
            'html_auto' => $this->fromHtmlAuto($source),
            default => throw new RadarSourceException('tipo fonte sconosciuto: '.($source['type'] ?? '(vuoto)')),
        };

        if ($source['fetch_detail'] ?? false) {
            $limit = (int) config('radar.http.detail_pages', 15);

            foreach (array_slice(array_keys($items), 0, $limit) as $i) {
                // Il dettaglio è un di più: se manca, la fonte non cade.
                try {
                    $items[$i]['body'] = mb_substr($this->pageText($this->get($items[$i]['url'])->body()), 0, 12000);
                    $items[$i]['deadline_on'] ??= ItalianDates::extractDeadline($items[$i]['body']);
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return $items;
    }

    // ------------------------------------------------------------------ RSS

    /**
     * @param  array<string, mixed>  $source
     * @return array<int, array<string, mixed>>
     */
    private function fromRss(array $source): array
    {
        $raw = $this->get($source['url'])->body();

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string(ltrim($raw), options: LIBXML_NOCDATA);
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            throw new RadarSourceException('feed illeggibile');
        }

        // RSS 2.0 (channel/item) oppure Atom (entry).
        $entries = isset($xml->channel) ? $xml->channel->item : $xml->entry;
        $isAtom = ! isset($xml->channel);

        $out = [];
        $max = (int) ($source['max_items'] ?? 40);

        foreach ($entries as $entry) {
            if (count($out) >= $max) {
                break;
            }

            $title = $this->clean((string) $entry->title);

            if ($title === '') {
                continue;
            }

            if ($isAtom) {
                $link = (string) ($entry->link['href'] ?? '');
                $summary = $this->clean((string) ($entry->summary ?: $entry->content));
                $date = (string) ($entry->published ?: $entry->updated);
            } else {
                $link = trim((string) $entry->link);
                $summary = $this->clean((string) $entry->description);
                $date = (string) $entry->pubDate;
            }

            $out[] = [
                'title' => $title,
                'url' => $link !== '' ? $link : $source['url'],
                'summary' => mb_substr($summary, 0, 1500),
                'body' => '',
                'published_on' => ItalianDates::normalize($date),
                'deadline_on' => ItalianDates::extractDeadline($title.'. '.$summary),
            ];
        }

        return $out;
    }

    // -------------------------------------------------------------- WP-JSON

    /**
     * @param  array<string, mixed>  $source
     * @return array<int, array<string, mixed>>
     */
    private function fromWpJson(array $source): array
    {
        $url = $source['url'];
        $max = (int) ($source['max_items'] ?? 40);

        if (! str_contains($url, 'per_page')) {
            $url .= (str_contains($url, '?') ? '&' : '?').'per_page='.min($max, 50);
        }

        $posts = $this->get($url)->json();

        if (! is_array($posts) || ! array_is_list($posts)) {
            throw new RadarSourceException('risposta JSON inattesa (non è una lista di post)');
        }

        $out = [];

        foreach ($posts as $post) {
            $title = $this->clean((string) ($post['title']['rendered'] ?? ''));

            if ($title === '') {
                continue;
            }

            $excerpt = $this->clean((string) ($post['excerpt']['rendered'] ?? ''));
            $content = $this->clean((string) ($post['content']['rendered'] ?? ''));
            $text = $content !== '' ? $content : $excerpt;

            $out[] = [
                'title' => $title,
                'url' => (string) ($post['link'] ?? $source['url']),
                'summary' => mb_substr($excerpt !== '' ? $excerpt : $content, 0, 1500),
                'body' => mb_substr($text, 0, 12000),
                'published_on' => ItalianDates::normalize((string) ($post['date'] ?? '')),
                'deadline_on' => ItalianDates::extractDeadline($title.'. '.$text),
            ];
        }

        return $out;
    }

    // ----------------------------------------------------------------- HTML

    /**
     * @param  array<string, mixed>  $source
     * @return array<int, array<string, mixed>>
     */
    private function fromHtml(array $source): array
    {
        $sel = (array) ($source['selectors'] ?? []);

        if (empty($sel['item'])) {
            throw new RadarSourceException("selettore 'item' mancante in configurazione");
        }

        $xpath = $this->xpath($this->get($source['url'])->body());
        $css = new CssSelectorConverter;
        $base = $source['base_url'] ?? $this->origin($source['url']);
        $max = (int) ($source['max_items'] ?? 40);

        $one = function (DOMNode $node, ?string $selector) use ($xpath, $css): ?DOMElement {
            if ($selector === null || $selector === '') {
                return null;
            }
            $found = $xpath->query($css->toXPath($selector, 'descendant-or-self::'), $node);
            $first = $found === false ? null : $found->item(0);

            return $first instanceof DOMElement ? $first : null;
        };

        $out = [];
        $nodes = $xpath->query($css->toXPath($sel['item']));

        foreach ($nodes === false ? [] : $nodes as $node) {
            if (count($out) >= $max) {
                break;
            }

            $titleNode = $one($node, $sel['title'] ?? null) ?? $node;
            $title = $this->clean($titleNode->textContent);

            if (mb_strlen($title) < 8) {
                continue;
            }

            $linkNode = $one($node, $sel['link'] ?? null)
                ?? ($titleNode instanceof DOMElement && $titleNode->nodeName === 'a' ? $titleNode : $one($node, 'a'));
            $href = $linkNode?->getAttribute('href');

            $summaryNode = $one($node, $sel['summary'] ?? null);
            $summary = $summaryNode !== null ? $this->clean($summaryNode->textContent) : '';
            if ($summary === '') {
                $summary = mb_substr($this->clean($node->textContent), 0, 600);
            }

            $dateNode = $one($node, $sel['date'] ?? null);
            $published = $dateNode === null ? null
                : ItalianDates::normalize($this->clean($dateNode->textContent) ?: $dateNode->getAttribute('datetime'));

            $deadlineNode = $one($node, $sel['deadline'] ?? null);
            $deadline = $deadlineNode === null ? null : ItalianDates::normalize($this->clean($deadlineNode->textContent));

            if ($deadline !== null && ItalianDates::isPlaceholder($deadline)) {
                $deadline = null;
            }

            $out[] = [
                'title' => $title,
                'url' => $href ? $this->absolute($base, $href) : $source['url'],
                'summary' => mb_substr($summary, 0, 1500),
                'body' => '',
                'published_on' => $published,
                'deadline_on' => $deadline ?? ItalianDates::extractDeadline($title.'. '.$summary),
            ];
        }

        if ($out === []) {
            throw new RadarSourceException("il selettore '{$sel['item']}' non ha trovato nulla: il sito è cambiato?");
        }

        return $out;
    }

    /**
     * Quando non si conosce la struttura: i link che PARLANO di bandi.
     *
     * Rumoroso per costruzione: serve a non perdere nulla, e a valle è il
     * filtro a scartare.
     *
     * @param  array<string, mixed>  $source
     * @return array<int, array<string, mixed>>
     */
    private function fromHtmlAuto(array $source): array
    {
        $xpath = $this->xpath($this->get($source['url'])->body());
        $base = $source['base_url'] ?? $this->origin($source['url']);
        $max = (int) ($source['max_items'] ?? 40);

        $seen = [];
        $out = [];
        $links = $xpath->query('//a[@href]');

        foreach ($links === false ? [] : $links as $a) {
            if (! $a instanceof DOMElement) {
                continue;
            }

            $title = $this->clean($a->textContent);

            if (mb_strlen($title) < 15 || preg_match(self::LINK_SKIP, $title)) {
                continue;
            }

            $parent = $this->closest($a, ['li', 'article', 'div', 'tr', 'td']);
            $context = $parent !== null ? mb_substr($this->clean($parent->textContent), 0, 400) : $title;

            if (! preg_match(self::LINK_WORDS, $title) && ! preg_match(self::LINK_WORDS, $context)) {
                continue;
            }

            $href = $a->getAttribute('href');

            if (str_starts_with($href, 'mailto:') || str_starts_with($href, 'javascript:')) {
                continue;
            }

            $url = $this->absolute($base, $href);

            if (isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;

            $out[] = [
                'title' => mb_substr($title, 0, 300),
                'url' => $url,
                'summary' => mb_substr($context, 0, 1000),
                'body' => '',
                'published_on' => null,
                'deadline_on' => ItalianDates::extractDeadline($context),
            ];

            if (count($out) >= $max) {
                break;
            }
        }

        if ($out === []) {
            throw new RadarSourceException('nessun link riconducibile a bandi nella pagina');
        }

        return $out;
    }

    // ------------------------------------------------------------- servizio

    /**
     * Una GET cortese: pausa per host, tentativi con attesa crescente.
     */
    private function get(string $url): Response
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $pause = (float) config('radar.http.pause_seconds', 1.2);
        $wait = $pause - (microtime(true) - ($this->lastRequest[$host] ?? 0.0));

        if ($wait > 0) {
            usleep((int) ($wait * 1_000_000));
        }

        $retries = max(1, (int) config('radar.http.retries', 3));
        $lastError = null;

        for ($n = 0; $n < $retries; $n++) {
            try {
                $response = Http::withHeaders([
                    'User-Agent' => (string) config('radar.http.user_agent'),
                    'Accept-Language' => 'it-IT,it;q=0.9',
                ])->timeout((int) config('radar.http.timeout', 25))->get($url);

                $this->lastRequest[$host] = microtime(true);

                if ($response->successful()) {
                    return $response;
                }

                // Sovraccarico: si riprova. Il resto è una risposta, non un caso.
                if (in_array($response->status(), [429, 503], true)) {
                    $lastError = 'HTTP '.$response->status();
                    $this->backoff(3 * ($n + 1));

                    continue;
                }

                throw new RadarSourceException('HTTP '.$response->status());
            } catch (ConnectionException $e) {
                $lastError = $e->getMessage();
                $this->backoff(2 * ($n + 1));
            }
        }

        throw new RadarSourceException('irraggiungibile: '.$lastError);
    }

    private function backoff(int $seconds): void
    {
        if ((float) config('radar.http.pause_seconds', 1.2) > 0) {
            sleep($seconds);
        }
    }

    /**
     * Il testo leggibile di una pagina, senza script, stili e navigazione.
     */
    private function pageText(string $html): string
    {
        $xpath = $this->xpath($html);

        foreach (['script', 'style', 'nav', 'header', 'footer'] as $tag) {
            $nodes = $xpath->query('//'.$tag);
            foreach ($nodes === false ? [] : iterator_to_array($nodes) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        $body = $xpath->query('//body')->item(0) ?? $xpath->document->documentElement;

        return $this->clean($body->textContent ?? '');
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

    /**
     * @param  array<int, string>  $tags
     */
    private function closest(DOMNode $node, array $tags): ?DOMNode
    {
        for ($p = $node->parentNode; $p !== null; $p = $p->parentNode) {
            if (in_array(strtolower($p->nodeName), $tags, true)) {
                return $p;
            }
        }

        return null;
    }

    /**
     * Testo da HTML: niente tag, entità sciolte, spazi compattati. Gli
     * spazi davanti ai tag evitano che «<p>uno</p><p>due</p>» diventi «unodue».
     */
    private function clean(string $text): string
    {
        $text = strip_tags(str_replace('<', ' <', $text));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function origin(string $url): string
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');
    }

    private function absolute(string $base, string $href): string
    {
        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $href)) {
            return $href;
        }

        if (str_starts_with($href, '//')) {
            return (parse_url($base, PHP_URL_SCHEME) ?: 'https').':'.$href;
        }

        if (str_starts_with($href, '/')) {
            return $this->origin($base).$href;
        }

        return rtrim($base, '/').'/'.$href;
    }
}
