<?php

namespace App\Services\Grants\Reading;

use App\Support\TlsVerification;
use Closure;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Scarica pagine e file pubblici da un indirizzo scritto da una persona o
 * trovato in una pagina.
 *
 * L'indirizzo non è fidato: si accetta solo un server pubblico, si ricontrolla
 * a ogni rinvio e ci si collega all'IP appena verificato. Un accesso riservato
 * o un blocco del sito si riferisce, non si aggira.
 */
class PublicFileClient
{
    public const MAX_BYTES = 25 * 1024 * 1024;

    private const MAX_REDIRECTS = 5;

    /** @var array<string, float> */
    private array $lastRequest = [];

    /**
     * @param  (Closure(string): array<int, string>)|null  $resolver  da nome a indirizzi IP
     */
    public function __construct(private readonly ?Closure $resolver = null) {}

    /**
     * @param  array<string, string>  $headers
     * @return array{response: Response, url: string}
     *
     * @throws DownloadRefused
     */
    public function get(string $url, array $headers = []): array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $response = $this->request($url, $headers);

            if ($response->status() === 304 || ! $response->redirect()) {
                return ['response' => $this->accepted($response), 'url' => $url];
            }

            $url = $this->follow($url, (string) $response->header('Location'));
        }

        throw new DownloadRefused('Il sito rimanda da una pagina all\'altra senza arrivare al file.');
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function request(string $url, array $headers): Response
    {
        [$host, $port, $ip] = $this->publicAddress($url);
        $this->pause($host);
        $tooBig = false;

        try {
            return Http::withHeaders($headers + [
                'User-Agent' => (string) config('radar.http.user_agent'),
                'Accept-Language' => 'it-IT,it;q=0.9',
            ])
                ->withOptions([
                    'verify' => TlsVerification::for('grants'),
                    'allow_redirects' => false,
                    'curl' => [CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $host, $port, str_contains($ip, ':') ? '['.$ip.']' : $ip)]],
                    'progress' => function (mixed $total, mixed $downloaded) use (&$tooBig): void {
                        if (max((int) $total, (int) $downloaded) > self::MAX_BYTES) {
                            $tooBig = true;

                            throw new DownloadRefused('troppo grande');
                        }
                    },
                ])
                ->timeout(90)
                ->connectTimeout(15)
                ->get($url);
        } catch (Throwable $exception) {
            throw new DownloadRefused(match (true) {
                $tooBig => $this->tooBigMessage(),
                str_contains(mb_strtolower($exception->getMessage()), 'certificate') => 'Il certificato di sicurezza del sito non è valido.',
                default => 'Il sito non risponde.',
            }, previous: $exception);
        }
    }

    private function accepted(Response $response): Response
    {
        if ($response->status() !== 304 && ! $response->successful()) {
            throw new DownloadRefused(match (true) {
                in_array($response->status(), [401, 403, 407, 451], true) => 'Il sito non permette di scaricarlo: accesso riservato o bloccato.',
                in_array($response->status(), [404, 410], true) => 'Il link non funziona più: il file non c\'è.',
                $response->status() === 429 => 'Il sito limita le richieste: riprova più tardi.',
                $response->serverError() => 'Il sito in questo momento ha un problema: riprova più tardi.',
                default => 'Il sito ha rifiutato la richiesta (codice '.$response->status().').',
            });
        }

        if (strlen($response->body()) > self::MAX_BYTES) {
            throw new DownloadRefused($this->tooBigMessage());
        }

        return $response;
    }

    private function tooBigMessage(): string
    {
        return 'Il file supera i '.(self::MAX_BYTES / 1024 / 1024).' MB.';
    }

    /**
     * @return array{0: string, 1: int, 2: string} nome, porta, IP verificato
     */
    private function publicAddress(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = trim(strtolower((string) ($parts['host'] ?? '')), '[]');
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || ! in_array($port, [80, 443], true)) {
            throw new DownloadRefused('L\'indirizzo non è quello di una pagina web pubblica.');
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->resolve($host);

        if ($addresses === []) {
            throw new DownloadRefused('Il sito non si trova: controlla l\'indirizzo.');
        }

        foreach ($addresses as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                throw new DownloadRefused('L\'indirizzo non è quello di una pagina web pubblica.');
            }
        }

        return [$host, $port, $addresses[0]];
    }

    /** @return array<int, string> */
    private function resolve(string $host): array
    {
        return $this->resolver !== null ? ($this->resolver)($host) : (gethostbynamel($host) ?: []);
    }

    private function follow(string $from, string $location): string
    {
        $location = trim($location);

        if ($location === '') {
            throw new DownloadRefused('Il sito rimanda a una pagina che non indica.');
        }

        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $location) === 1) {
            return $location;
        }

        $scheme = (string) parse_url($from, PHP_URL_SCHEME);

        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }

        $path = (string) (parse_url($from, PHP_URL_PATH) ?: '/');
        $folder = substr($path, 0, (int) strrpos($path, '/') + 1);

        return $scheme.'://'.parse_url($from, PHP_URL_HOST).(str_starts_with($location, '/') ? $location : $folder.$location);
    }

    /** Cortesia verso i portali della PA, che spesso girano su server piccoli. */
    private function pause(string $host): void
    {
        $wait = (float) config('radar.http.pause_seconds', 1.2) - (microtime(true) - ($this->lastRequest[$host] ?? 0.0));

        if ($wait > 0 && isset($this->lastRequest[$host])) {
            usleep((int) ($wait * 1_000_000));
        }

        $this->lastRequest[$host] = microtime(true);
    }
}
