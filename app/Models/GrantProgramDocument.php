<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;

/**
 * Un documento ufficiale del bando: avviso, rettifica, FAQ, allegato.
 *
 * Una versione nuova non cancella la vecchia: i valori già confermati citano
 * la pagina di quella.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_program_id
 * @property string $kind
 * @property string $title
 * @property string|null $source_url
 * @property int|null $uploaded_by
 * @property string|null $etag
 * @property string|null $last_modified
 * @property string $sha256
 * @property int $version
 * @property bool $is_current
 * @property Carbon $acquired_at
 * @property Carbon|null $issued_on
 * @property string $disk
 * @property string $path
 * @property string $original_filename
 * @property string $mime_type
 * @property int $size
 * @property string|null $text_status
 * @property int|null $pages
 * @property string|null $scan_status
 * @property-read GrantProgram|null $program
 * @property-read DriveCopy|null $driveCopy
 */
class GrantProgramDocument extends Model
{
    use BelongsToTenant;

    public const RETTIFICA = 'rettifica';

    public const AVVISO = 'avviso';

    public const FAQ = 'faq';

    public const ALLEGATO = 'allegato';

    public const MODULISTICA = 'modulistica';

    public const LIBERATORIA = 'liberatoria';

    /** In ordine di peso: una rettifica corregge l'avviso. */
    public const KINDS = [
        self::RETTIFICA => 'Rettifica o proroga',
        self::AVVISO => 'Avviso',
        self::FAQ => 'FAQ',
        self::ALLEGATO => 'Allegato',
        self::MODULISTICA => 'Modulistica',
        self::LIBERATORIA => 'Liberatoria',
    ];

    public const TEXT_READABLE = 'testo';

    /** Pagine fotografate: le legge il modello guardandole. */
    public const TEXT_SCAN = 'scansione';

    public const TEXT_UNKNOWN = 'illeggibile';

    protected $fillable = [
        'tenant_id', 'grant_program_id', 'kind', 'title', 'source_url', 'uploaded_by', 'etag', 'last_modified',
        'sha256', 'version', 'is_current', 'acquired_at', 'issued_on', 'disk', 'path', 'original_filename',
        'mime_type', 'size', 'text_status', 'pages', 'scan_status',
    ];

    protected function casts(): array
    {
        return [
            'is_current' => 'boolean',
            'acquired_at' => 'datetime',
            'issued_on' => 'date',
        ];
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    /** @return MorphOne<DriveCopy, $this> */
    public function driveCopy(): MorphOne
    {
        return $this->morphOne(DriveCopy::class, 'source');
    }

    public function isPdf(): bool
    {
        return $this->mime_type === 'application/pdf';
    }

    /**
     * Ogni PDF, anche la modulistica: l'elenco dei documenti da allegare sta
     * spesso solo nel modulo di domanda, e il tipo viene dal testo di un link.
     */
    public function isWorthReading(): bool
    {
        return $this->isPdf();
    }

    public function label(): string
    {
        return $this->title.($this->version > 1 ? ' (versione '.$this->version.')' : '');
    }
}
