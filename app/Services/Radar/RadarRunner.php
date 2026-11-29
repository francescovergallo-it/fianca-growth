<?php

namespace App\Services\Radar;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Il giro completo del radar: raccolta e schede, uno alla volta.
 *
 * Lo usano lo scheduler delle 06:40 (fianca:radar-collect) e il tasto «Fai
 * il giro adesso» della pagina Radar (RadarCollectJob). Il blocco evita due
 * giri insieme: un amministratore che preme il tasto alle 06:41 non deve
 * raddoppiare le richieste ai portali della PA, né le schede pagate.
 */
class RadarRunner
{
    public const LOCK = 'radar:collect';

    public function __construct(
        private readonly RadarCollector $collector,
        private readonly RadarEnricher $enricher,
    ) {}

    /**
     * @return array{started: bool, collect: ?array<string, mixed>, sheets: ?array<string, int>}
     */
    public function run(bool $withAi = true, ?User $actor = null): array
    {
        $lock = Cache::lock(self::LOCK, 2 * 60 * 60);

        if (! $lock->get()) {
            return ['started' => false, 'collect' => null, 'sheets' => null];
        }

        try {
            $collect = $this->collector->collect();
            $sheets = $withAi ? $this->enricher->enrichPending(actor: $actor) : null;

            return ['started' => true, 'collect' => $collect, 'sheets' => $sheets];
        } finally {
            $lock->release();
        }
    }
}
