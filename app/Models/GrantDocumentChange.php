<?php

namespace App\Models;

use App\Enums\GrantPhase;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una modifica ai documenti richiesti di una pratica: chi, quando, che cosa e
 * se valeva solo qui o per tutto il bando. È per lo studio: il cliente non la vede.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $batch
 * @property int $grant_application_id
 * @property int|null $grant_application_document_id
 * @property string $scope
 * @property string $action
 * @property string $title
 * @property GrantPhase $phase
 * @property int $phase_number
 * @property string|null $reason
 * @property int|null $user_id
 * @property Carbon $created_at
 * @property-read GrantApplication|null $application
 * @property-read User|null $user
 */
class GrantDocumentChange extends Model
{
    use BelongsToTenant;

    public const SCOPE_APPLICATION = 'application';

    public const SCOPE_PROGRAM = 'program';

    public const ADDED = 'added';

    public const REMOVED = 'removed';

    public const MANDATORY = 'mandatory';

    public const OPTIONAL = 'optional';

    public const EXCLUDED = 'excluded';

    public const READMITTED = 'readmitted';

    /** @var array<string, string> */
    public const LABELS = [
        self::ADDED => 'Aggiunto',
        self::REMOVED => 'Tolto dal bando',
        self::MANDATORY => 'Ora obbligatorio',
        self::OPTIONAL => 'Ora facoltativo',
        self::EXCLUDED => 'Non richiesto per questo cliente',
        self::READMITTED => 'Richiesto di nuovo',
    ];

    protected $fillable = [
        'tenant_id', 'batch', 'grant_application_id', 'grant_application_document_id',
        'scope', 'action', 'title', 'phase', 'phase_number', 'reason', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'phase' => GrantPhase::class,
            'phase_number' => 'integer',
        ];
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
