<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un documento che lo studio aggiunge allo Spazio AI di un bando.
 *
 * Non è un documento ufficiale: non entra nella lettura dei dati del bando e
 * nelle risposte si riconosce.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_program_id
 * @property int|null $uploaded_by
 * @property string $title
 * @property string $original_filename
 * @property string $disk
 * @property string $path
 * @property int $size
 * @property string $sha256
 * @property string|null $text_status
 * @property int|null $pages
 * @property string|null $scan_status
 * @property Carbon|null $created_at
 * @property-read User|null $uploader
 */
class GrantSpaceFile extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'grant_program_id', 'uploaded_by', 'title', 'original_filename', 'disk', 'path', 'size', 'sha256',
        'text_status', 'pages', 'scan_status',
    ];

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function label(): string
    {
        return $this->title;
    }
}
