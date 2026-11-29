<?php

namespace App\Jobs;

use App\Jobs\Concerns\UsesHubAiDelegation;
use App\Models\User;
use App\Services\Radar\RadarRunner;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Il giro del radar chiesto a mano dalla pagina Radar.
 *
 * In coda e non nella richiesta: il giro dura minuti, e una pagina che
 * aspetta minuti si ricarica, e il giro parte due volte.
 */
class RadarCollectJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use UsesHubAiDelegation;

    // Il giro intero, con le pause di cortesia, sta abbondantemente in mezz'ora.
    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public ?int $requestedBy = null) {}

    public function handle(RadarRunner $runner): void
    {
        $runner->run(actor: $this->requestedBy !== null ? User::query()->find($this->requestedBy) : null);
    }
}
