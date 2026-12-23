<?php

namespace App\Services\Radar;

use App\Enums\GrantDeadlineType;
use App\Models\RadarItem;
use App\Models\RadarRun;
use App\Models\RadarSourceHealth;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Il giro del radar: raccoglie, filtra, dà il punteggio, ricorda.
 *
 * Alla seconda raccolta distingue i bandi nuovi da quelli già noti e da
 * quelli il cui testo è cambiato (una proroga, una rettifica): un avviso già
 * visto che cambia torna in coda come «aggiornato», perché chi l'ha
 * guardato deve riguardarlo.
 */
class RadarCollector
{
    public function __construct(private readonly RadarFetcher $fetcher) {}

    /**
     * @param  string|null  $only  una sola fonte, per provarla
     * @param  bool  $dryRun  non salva niente: restituisce le voci tenute
     * @return array{run: ?RadarRun, counts: array<string, int>, detail: array<string, string>, kept: array<int, array<string, mixed>>}
     */
    public function collect(?string $only = null, bool $dryRun = false): array
    {
        $sources = $this->sources($only);
        $minScore = (float) config('radar.min_score', 2.5);

        /*
         * Il giro si registra quando PARTE, con `finished_at` vuoto: la pagina
         * del radar lo mostra «in corso» e il tasto per forzarlo non ne fa
         * partire un secondo. Un giro dura minuti (pausa di cortesia fra le
         * richieste allo stesso sito).
         */
        $run = $dryRun ? null : RadarRun::query()->create(['started_at' => Carbon::now()]);

        $counts = ['new' => 0, 'updated' => 0, 'unchanged' => 0, 'discarded' => 0, 'sources_ok' => 0, 'sources_failed' => 0, 'expired' => 0];
        $detail = [];
        $kept = [];

        foreach ($sources as $key => $source) {
            try {
                $items = $this->fetcher->fetch($source);
            } catch (Throwable $e) {
                $message = $e instanceof RadarSourceException ? $e->getMessage() : 'imprevisto: '.$e->getMessage();
                $counts['sources_failed']++;
                $detail[$key] = 'KO: '.$message;

                if (! $dryRun) {
                    $this->markHealth($key, false, $message);
                }

                if (! $e instanceof RadarSourceException) {
                    Log::warning('[Radar] Fonte in errore imprevisto.', ['source' => $key, 'error' => $e->getMessage()]);
                }

                continue;
            }

            $relevant = 0;

            foreach ($items as $item) {
                /*
                 * Prima del punteggio: è davvero un avviso? Notizie, immagini e
                 * voci di menu contengono le stesse parole dei bandi, e senza
                 * questo controllo arrivano in cima proprio per quel motivo.
                 */
                $reason = RadarFilter::rejectionReason(
                    $item['title'],
                    onlyCalls: (bool) ($source['only_calls'] ?? false),
                    newsFeed: (bool) ($source['news_feed'] ?? false),
                    publishedOn: $item['published_on'],
                    deadlineOn: $item['deadline_on'],
                );

                if ($reason !== null) {
                    $counts['discarded']++;

                    continue;
                }

                $classified = RadarScoring::classify($item['title'], $item['summary'], $item['body']);

                if ($classified['score'] < $minScore) {
                    $counts['discarded']++;

                    continue;
                }

                $relevant++;

                $row = $item + [
                    'source_key' => $key,
                    'source_name' => $source['name'] ?? $key,
                    'level' => $source['level'] ?? null,
                    'themes' => $classified['themes'],
                    'score' => $classified['score'],
                    'score_detail' => $classified['detail'],
                    'category' => RadarScoring::category($classified['themes'])[0],
                    'notice_status' => RadarScoring::noticeStatus($item['title'], $item['summary'], $item['body']),
                    'deadline_type' => match (true) {
                        RadarScoring::declaresExhaustion($item['title'], $item['summary'], $item['body']) => GrantDeadlineType::UntilExhausted->value,
                        $item['deadline_on'] !== null => GrantDeadlineType::Fixed->value,
                        default => GrantDeadlineType::Unknown->value,
                    },
                ];

                if ($dryRun) {
                    $kept[] = $row;

                    continue;
                }

                $outcome = $this->upsert($row);
                $counts[$outcome]++;
            }

            $counts['sources_ok']++;
            $detail[$key] = sprintf('OK: %d elementi, %d rilevanti', count($items), $relevant);

            if (! $dryRun) {
                $this->markHealth($key, true, sprintf('%d elementi, %d rilevanti', count($items), $relevant));
            }
        }

        if ($dryRun) {
            return ['run' => null, 'counts' => $counts, 'detail' => $detail, 'kept' => $kept];
        }

        $counts['expired'] = $this->markExpired();

        $run?->forceFill([
            'finished_at' => Carbon::now(),
            'sources_ok' => $counts['sources_ok'],
            'sources_failed' => $counts['sources_failed'],
            'new_items' => $counts['new'],
            'updated_items' => $counts['updated'],
            'discarded_items' => $counts['discarded'],
            'detail' => $detail,
        ])->save();

        return ['run' => $run, 'counts' => $counts, 'detail' => $detail, 'kept' => []];
    }

    /**
     * Le fonti attive, oppure la sola richiesta (anche se spenta: provarla
     * è il modo per decidere se accenderla).
     *
     * @return array<string, array<string, mixed>>
     */
    public function sources(?string $only = null): array
    {
        /** @var array<string, array<string, mixed>> $all */
        $all = (array) config('radar.sources', []);

        if ($only !== null) {
            if (! isset($all[$only])) {
                throw new RadarSourceException("fonte «{$only}» non presente in config/radar.php");
            }

            return [$only => $all[$only]];
        }

        return array_filter($all, fn (array $s): bool => (bool) ($s['active'] ?? true));
    }

    /**
     * L'identità stabile di un avviso: la URL senza query è la chiave
     * naturale, fonte + titolo il ripiego. Lo stesso calcolo di radar-bandi,
     * così un avviso resta lo stesso fra i due programmi.
     */
    public static function uid(string $sourceKey, string $title, string $url): string
    {
        $base = rtrim(explode('?', $url)[0], '/');

        if ($base === '') {
            $slug = mb_substr((string) preg_replace('/ /', '-', (string) preg_replace('/[^a-z0-9 ]/', '', (string) preg_replace('/\s+/', ' ', mb_strtolower(trim($title))))), 0, 90);
            $base = $sourceKey.':'.$slug;
        }

        return substr(sha1($base), 0, 16);
    }

    /**
     * Cambia quando cambia quello che si legge dell'avviso: titolo,
     * sommario, scadenza, stato.
     *
     * @param  array<string, mixed>  $row
     */
    private static function contentHash(array $row): string
    {
        return substr(sha1(implode('|', [
            $row['title'],
            $row['summary'],
            $row['deadline_on'] ?? 'None',
            $row['notice_status'] ?? '',
        ])), 0, 16);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return 'new'|'updated'|'unchanged'
     */
    private function upsert(array $row): string
    {
        $now = Carbon::now();
        $uid = self::uid($row['source_key'], $row['title'], $row['url']);
        $existing = RadarItem::query()->where('uid', $uid)->first();

        /*
         * Dal testo si leggono solo date future: passata la scadenza, la
         * stessa pagina «non ha più» una data. Non è persa, è passata, e la
         * voce deve uscire dalla coda come scaduta. Se la pagina parla di
         * proroga la data vecchia non vale più.
         */
        if ($existing?->deadline_on !== null
            && $row['deadline_on'] === null
            && $row['notice_status'] !== 'prorogato'
            && $existing->deadline_on->lt(Carbon::today())) {
            $row['deadline_on'] = $existing->deadline_on->toDateString();
            $row['deadline_type'] = $existing->deadline_type->value ?? GrantDeadlineType::Fixed->value;
        }

        $hash = self::contentHash($row);

        $attributes = [
            'source_key' => $row['source_key'],
            'source_name' => $row['source_name'],
            'level' => $row['level'],
            'title' => mb_substr($row['title'], 0, 500),
            'url' => $row['url'],
            'summary' => $row['summary'],
            'body' => $row['body'] !== '' ? $row['body'] : null,
            'published_on' => $row['published_on'],
            'deadline_on' => $row['deadline_on'],
            'deadline_type' => $row['deadline_type'],
            'themes' => $row['themes'],
            'category' => $row['category'],
            'score' => $row['score'],
            'score_detail' => $row['score_detail'],
            'notice_status' => $row['notice_status'],
            'content_hash' => $hash,
            'last_checked_at' => $now,
        ];

        if ($existing === null) {
            RadarItem::query()->create($attributes + [
                'uid' => $uid,
                'status' => RadarItem::STATUS_NEW,
                'first_seen_at' => $now,
                'last_changed_at' => $now,
            ]);

            return 'new';
        }

        if ($existing->content_hash === $hash) {
            // Il tipo si aggiorna anche qui: le voci di prima non l'hanno.
            $existing->forceFill(['last_checked_at' => $now, 'deadline_type' => $row['deadline_type']])->save();

            return 'unchanged';
        }

        /*
         * Il testo è cambiato. Chi l'aveva già guardato lo deve riguardare:
         * «visto» torna «aggiornato». Uno scartato resta scartato e un
         * promosso resta promosso: la data di cambio basta a dirlo, e il
         * catalogo si aggiorna a mano da chi ne risponde.
         */
        $status = $existing->status === RadarItem::STATUS_SEEN
            ? RadarItem::STATUS_UPDATED
            : $existing->status;

        $existing->forceFill($attributes + [
            'status' => $status,
            'last_changed_at' => $now,
        ])->save();

        return 'updated';
    }

    private function markHealth(string $key, bool $ok, string $message): void
    {
        $health = RadarSourceHealth::query()->firstOrNew(['source_key' => $key]);

        if ($ok) {
            $health->last_success_at = Carbon::now();
            $health->consecutive_failures = 0;
        } else {
            $health->last_error_at = Carbon::now();
            $health->consecutive_failures = (int) $health->consecutive_failures + 1;
        }

        $health->message = mb_substr($message, 0, 500);
        $health->save();
    }

    /**
     * Le voci ancora da decidere con la scadenza passata escono dalla coda.
     */
    private function markExpired(): int
    {
        return RadarItem::query()
            ->whereIn('status', RadarItem::OPEN_STATUSES)
            ->whereNotNull('deadline_on')
            ->whereDate('deadline_on', '<', Carbon::today())
            ->update(['status' => RadarItem::STATUS_EXPIRED, 'updated_at' => Carbon::now()]);
    }
}
