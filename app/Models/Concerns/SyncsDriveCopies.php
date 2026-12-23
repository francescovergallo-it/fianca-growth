<?php

namespace App\Models\Concerns;

use App\Services\Drive\DriveCopyRemover;

/**
 * Eliminare in Growth toglie anche la copia dal Drive; ripristinare la rifà.
 *
 * Sul modello e non nel controller: vale per ogni strada che elimina.
 */
trait SyncsDriveCopies
{
    protected static function bootSyncsDriveCopies(): void
    {
        static::deleted(fn (self $model) => app(DriveCopyRemover::class)->sync($model));
        static::restored(fn (self $model) => app(DriveCopyRemover::class)->sync($model));
    }
}
