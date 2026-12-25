<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Il testo di una pagina di un PDF, estratto una volta sola.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int|null $grant_program_document_id
 * @property int|null $grant_space_file_id
 * @property int $page
 * @property string $text
 */
class GrantTextPage extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $fillable = ['tenant_id', 'grant_program_document_id', 'grant_space_file_id', 'page', 'text'];
}
