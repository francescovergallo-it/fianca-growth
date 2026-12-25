<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Che cosa ha deciso il proprio studio su un avviso del radar.
 *
 * È solo un segno: seguire non crea il bando, né cartelle, né scarica file.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $radar_item_id
 * @property string $stage
 * @property string|null $note
 * @property int|null $decided_by
 * @property Carbon|null $updated_at
 * @property-read User|null $decider
 */
class RadarFollow extends Model
{
    use BelongsToTenant;

    public const INTERESTING = 'interessante';

    public const TO_STUDY = 'da_approfondire';

    public const TO_CATALOGUE = 'da_catalogare';

    public const DISCARDED = 'scartato';

    /** Le colonne della riunione, in ordine. */
    public const STAGES = [
        self::INTERESTING => 'Interessanti',
        self::TO_STUDY => 'Da approfondire',
        self::TO_CATALOGUE => 'Da mettere a catalogo',
        self::DISCARDED => 'Scartati',
    ];

    protected $fillable = ['tenant_id', 'radar_item_id', 'stage', 'note', 'decided_by'];

    /** @return BelongsTo<RadarItem, $this> */
    public function radarItem(): BelongsTo
    {
        return $this->belongsTo(RadarItem::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
