<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Services\Drive\DriveFolderBlueprint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * L'id di Drive di un nodo dell'archivio.
 *
 * Una riga per (proprietario, nodo): l'unicità è a database, così due
 * provisioning in parallelo sulla stessa azienda non creano due «01
 * Anagrafica».
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $owner_type
 * @property int $owner_id
 * @property string $node
 * @property string $drive_folder_id
 * @property string $name
 * @property bool $adopted
 */
class DriveFolder extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'owner_type',
        'owner_id',
        'node',
        'drive_folder_id',
        'name',
        'adopted',
    ];

    protected function casts(): array
    {
        return [
            'adopted' => 'boolean',
        ];
    }

    /**
     * Il proprietario: azienda, commessa o pratica.
     *
     * Nullo per i nodi dello studio, dove `owner_type` vale `'studio'` e non è
     * una classe di modello.
     *
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function isStudioNode(): bool
    {
        return $this->owner_type === DriveFolderBlueprint::OWNER_STUDIO;
    }
}
