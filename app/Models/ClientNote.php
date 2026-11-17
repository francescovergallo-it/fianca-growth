<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una nota interna sull'azienda: un verbale di riunione, un appunto.
 *
 * Tabella propria e non il campo `clients.notes`: quello è testo libero su
 * una scheda che si modifica, e appenderci ogni verbale significherebbe che
 * un salvataggio distratto cancella mezz'ora di riunione.
 *
 * `source` dice da dove viene. Una nota importata da Notion **non si modifica
 * in FIANCA**: il prossimo import la sovrascriverebbe, e un testo che
 * scompare senza spiegazione è il modo migliore di far smettere di fidarsi di
 * uno strumento. Si modifica dove è nata.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $client_id
 * @property string $title
 * @property string|null $body
 * @property string $source
 * @property string|null $external_id
 * @property string|null $external_url
 * @property string|null $content_hash
 * @property string|null $author_name
 * @property Carbon|null $occurred_on
 * @property int|null $created_by
 */
class ClientNote extends Model
{
    use BelongsToTenant;

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_NOTION = 'notion';

    protected $fillable = [
        'tenant_id',
        'client_id',
        'title',
        'body',
        'source',
        'external_id',
        'external_url',
        'content_hash',
        'author_name',
        'occurred_on',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'occurred_on' => 'date',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Viene da fuori? Allora qui è in sola lettura.
     */
    public function isExternal(): bool
    {
        return $this->source !== self::SOURCE_MANUAL;
    }

    public function sourceLabel(): string
    {
        return match ($this->source) {
            self::SOURCE_NOTION => 'importata da Notion',
            default => 'scritta in FIANCA',
        };
    }

    /**
     * @param  Builder<ClientNote>  $query
     */
    #[Scope]
    protected function fromNotion(Builder $query): void
    {
        $query->where('source', self::SOURCE_NOTION);
    }
}
