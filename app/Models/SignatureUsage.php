<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un uso di timbro o firma su un modulo: chi, quando, quale modulo, in base a
 * quale delega, con quale conferma. Non si cancella.
 *
 * @property int $id
 * @property int $signature_asset_id
 * @property int $delegation_id
 * @property ?int $grant_application_id
 * @property string $module
 * @property ?int $output_document_id
 * @property int $used_by
 * @property Carbon $used_at
 * @property string $confirmation
 */
class SignatureUsage extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'signature_asset_id',
        'delegation_id',
        'grant_application_id',
        'module',
        'output_document_id',
        'used_by',
        'used_at',
        'confirmation',
    ];

    protected function casts(): array
    {
        return ['used_at' => 'datetime'];
    }

    /** @return BelongsTo<SignatureAsset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(SignatureAsset::class, 'signature_asset_id');
    }

    /** @return BelongsTo<Delegation, $this> */
    public function delegation(): BelongsTo
    {
        return $this->belongsTo(Delegation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'used_by');
    }
}
