<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $grant_communication_id
 * @property string $disk
 * @property string $path
 * @property string $original_filename
 * @property string|null $mime_type
 * @property int|null $size_bytes
 */
class GrantCommunicationFile extends Model
{
    protected $fillable = ['disk', 'path', 'original_filename', 'mime_type', 'size_bytes'];

    protected $hidden = ['disk', 'path'];

    /** @return BelongsTo<GrantCommunication, $this> */
    public function communication(): BelongsTo
    {
        return $this->belongsTo(GrantCommunication::class, 'grant_communication_id');
    }
}
