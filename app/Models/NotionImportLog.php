<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Il registro di cosa ha fatto (e cosa non ha fatto) un import da Notion.
 *
 * Esiste per la regola decisa sull'import del CRM: **crea i clienti che non
 * esistono e non modifica mai quelli esistenti**; dove i dati divergono, le
 * differenze si *segnalano*. Una segnalazione che vive in un log di sistema o
 * in cache non è una segnalazione — fra un mese nessuno sa che la partita IVA
 * su Notion è diversa da quella in FIANCA. Qui resta scritta, con la pagina
 * da cui viene.
 *
 * Vale anche al contrario: una nota di riunione non importata perché non si
 * capisce di quale azienda parli deve *dirlo*. Scartarla in silenzio
 * significa che chi l'ha scritta crede che sia arrivata.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $target
 * @property string $outcome
 * @property string|null $notion_page_id
 * @property string|null $subject
 * @property string|null $detail
 * @property int|null $client_id
 * @property Carbon $imported_at
 */
class NotionImportLog extends Model
{
    use BelongsToTenant;

    public const TARGET_MEETING_NOTES = 'meeting_notes';

    public const TARGET_CRM = 'crm';

    /** Creato da zero in FIANCA. */
    public const OUTCOME_CREATED = 'created';

    /** Nota già presente, contenuto aggiornato. */
    public const OUTCOME_UPDATED = 'updated';

    /** Già allineato: niente da fare. */
    public const OUTCOME_UNCHANGED = 'unchanged';

    /** Non importato, con il motivo in `detail`. */
    public const OUTCOME_SKIPPED = 'skipped';

    /**
     * Il cliente esiste e i dati divergono.
     *
     * **Non si applica niente**: le differenze si leggono qui e si decide a
     * mano. FIANCA Growth resta la fonte di verità, e un import che
     * sovrascrive una partita IVA corretta con una sbagliata scritta di fretta
     * in Notion fa un danno che nessuno nota per mesi.
     */
    public const OUTCOME_DIFFERENCES = 'differences';

    protected $fillable = [
        'tenant_id',
        'target',
        'outcome',
        'notion_page_id',
        'subject',
        'detail',
        'client_id',
        'imported_at',
    ];

    protected function casts(): array
    {
        return [
            'imported_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function outcomeLabel(): string
    {
        return match ($this->outcome) {
            self::OUTCOME_CREATED => 'creato',
            self::OUTCOME_UPDATED => 'aggiornato',
            self::OUTCOME_UNCHANGED => 'già allineato',
            self::OUTCOME_DIFFERENCES => 'differenze da valutare',
            default => 'non importato',
        };
    }

    /**
     * Le righe che chiedono una decisione.
     *
     * Sono quelle che vanno in evidenza nella pagina Integrazioni: «già
     * allineato» non chiede niente a nessuno.
     *
     * @param  Builder<NotionImportLog>  $query
     */
    #[Scope]
    protected function needsAttention(Builder $query): void
    {
        $query->whereIn('outcome', [self::OUTCOME_SKIPPED, self::OUTCOME_DIFFERENCES]);
    }

    /**
     * @param  Builder<NotionImportLog>  $query
     */
    #[Scope]
    protected function forTarget(Builder $query, string $target): void
    {
        $query->where('target', $target);
    }
}
