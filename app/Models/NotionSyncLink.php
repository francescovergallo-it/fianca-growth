<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Il collegamento fra un record di FIANCA e una pagina di Notion.
 *
 * È la tabella che rende la sincronizzazione **idempotente**: senza, ogni
 * esecuzione creerebbe pagine nuove, e dopo una settimana di riallineamenti
 * notturni il database Notion conterrebbe sette copie di ogni pratica.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $syncable_type
 * @property int $syncable_id
 * @property string $target
 * @property string|null $notion_page_id
 * @property string|null $content_hash
 * @property Carbon|null $last_synced_at
 * @property string|null $last_error
 * @property int $failures
 */
class NotionSyncLink extends Model
{
    use BelongsToTenant;

    /** Le destinazioni possibili: corrispondono a `notion.databases`. */
    public const TARGET_APPLICATIONS = 'applications';

    public const TARGET_DEADLINES = 'deadlines';

    public const TARGET_ACTIONS = 'actions';

    public const TARGET_CLIENTS = 'clients';

    /**
     * Dopo quanti errori di fila si smette di riprovare da solo.
     *
     * Serve a non far ripartire ogni notte una sincronizzazione che fallisce
     * per un motivo che non si risolve da sé — un database rinominato, una
     * proprietà cancellata. L'errore resta visibile nella pagina
     * Integrazioni, dove qualcuno può risolverlo e riprovare a mano.
     */
    public const MAX_FAILURES = 5;

    protected $fillable = [
        'tenant_id',
        'syncable_type',
        'syncable_id',
        'target',
        'notion_page_id',
        'content_hash',
        'last_synced_at',
        'last_error',
        'failures',
    ];

    protected function casts(): array
    {
        return [
            'last_synced_at' => 'datetime',
            'failures' => 'integer',
        ];
    }

    /** @return MorphTo<Model, $this> */
    public function syncable(): MorphTo
    {
        return $this->morphTo();
    }

    public function hasPage(): bool
    {
        return filled($this->notion_page_id);
    }

    /**
     * Il contenuto è cambiato rispetto a quello già inviato?
     *
     * Se no, non si riscrive: Notion accetta circa 3 richieste al secondo, e
     * riscrivere ogni notte cento pratiche identiche consumerebbe il limite
     * lasciando in coda quelle davvero modificate.
     */
    public function needsUpdate(string $hash): bool
    {
        return ! $this->hasPage() || $this->content_hash !== $hash;
    }

    public function isBlocked(): bool
    {
        return $this->failures >= self::MAX_FAILURES;
    }

    /**
     * @param  Builder<NotionSyncLink>  $query
     */
    #[Scope]
    protected function failing(Builder $query): void
    {
        $query->whereNotNull('last_error')->where('failures', '>', 0);
    }

    /**
     * @param  Builder<NotionSyncLink>  $query
     */
    #[Scope]
    protected function forTarget(Builder $query, string $target): void
    {
        $query->where('target', $target);
    }
}
