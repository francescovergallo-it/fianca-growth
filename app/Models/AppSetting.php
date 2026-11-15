<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $key
 * @property string|null $value
 * @property bool $is_encrypted
 * @property string $group
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AppSetting extends Model
{
    protected $fillable = [
        'key',
        'value',
        'is_encrypted',
        'group',
        'updated_by',
    ];

    /**
     * Il valore grezzo non va esposto: per i segreti è un testo cifrato,
     * ma nemmeno i non-segreti servono al frontend in questa forma.
     */
    protected $hidden = [
        'value',
    ];

    protected function casts(): array
    {
        return [
            'is_encrypted' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
