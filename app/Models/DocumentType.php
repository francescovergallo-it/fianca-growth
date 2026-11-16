<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Tipo di documento (visura, bilancio, DURC, statuto, preventivo…).
 *
 * È una tabella e non un enum perché i bandi chiedono documenti che non si
 * possono prevedere, e l'operatore deve poterne aggiungere uno senza aspettare
 * un rilascio.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property int|null $default_validity_days
 * @property bool $is_base_document
 * @property bool $requires_year
 * @property int $sort_order
 * @property bool $is_active
 */
class DocumentType extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'description',
        'default_validity_days',
        'is_base_document',
        'requires_year',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'default_validity_days' => 'integer',
            'is_base_document' => 'boolean',
            'requires_year' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Data di scadenza di un documento di questo tipo.
     *
     * Restituisce null quando il tipo non scade: è diverso da «scade oggi», e
     * confonderli renderebbe tutti i documenti perennemente in scadenza.
     */
    public function expiryFor(?Carbon $documentDate): ?Carbon
    {
        if ($documentDate === null || $this->default_validity_days === null) {
            return null;
        }

        return $documentDate->copy()->addDays($this->default_validity_days);
    }

    public function expires(): bool
    {
        return $this->default_validity_days !== null;
    }

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * I documenti dell'azienda, riusabili fra pratiche diverse.
     */
    #[Scope]
    protected function base(Builder $query): void
    {
        $query->where('is_base_document', true);
    }
}
