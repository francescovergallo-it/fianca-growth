<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Per quanti giorni uno studio considera valido un tipo di documento.
 *
 * La riga c'è solo se lo studio ha scelto un valore diverso da quello comune.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $document_type_id
 * @property int|null $validity_days
 */
class DocumentTypeValidity extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'document_type_id', 'validity_days'];

    protected function casts(): array
    {
        return ['validity_days' => 'integer'];
    }
}
