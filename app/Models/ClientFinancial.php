<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Dati economici di un'azienda per un esercizio.
 *
 * Una riga per anno e non colonne sul cliente: la dimensione d'impresa si
 * valuta su due esercizi, e i dati dell'anno precedente servono anche a
 * mostrare l'andamento al cliente.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $client_id
 * @property int $year
 * @property float|null $revenue
 * @property float|null $balance_sheet_total
 * @property float|null $employees_ula
 * @property float|null $net_profit
 * @property string $source
 * @property int|null $extracted_from_document_id
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property string|null $notes
 */
class ClientFinancial extends Model
{
    use BelongsToTenant;
    use HasFactory;

    public const SOURCE_MANUAL = 'manual';

    /** Estratto dal bilancio con AI: resta da confermare. */
    public const SOURCE_AI = 'ai_extraction';

    protected $fillable = [
        'tenant_id',
        'client_id',
        'year',
        'revenue',
        'balance_sheet_total',
        'employees_ula',
        'net_profit',
        'source',
        'extracted_from_document_id',
        'confirmed_by',
        'confirmed_at',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'revenue' => 'float',
            'balance_sheet_total' => 'float',
            'employees_ula' => 'float',
            'net_profit' => 'float',
            'confirmed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function sourceDocument(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'extracted_from_document_id');
    }

    /**
     * Utilizzabile per il calcolo della dimensione d'impresa.
     *
     * Un dato estratto con AI e non confermato NON si usa: una classe
     * dimensionale sbagliata cambia l'intensità di aiuto, e l'errore
     * emergerebbe solo dal provvedimento.
     */
    public function isUsableForSizing(): bool
    {
        if ($this->source === self::SOURCE_AI && $this->confirmed_at === null) {
            return false;
        }

        return $this->employees_ula !== null
            && ($this->revenue !== null || $this->balance_sheet_total !== null);
    }

    public function needsConfirmation(): bool
    {
        return $this->source === self::SOURCE_AI && $this->confirmed_at === null;
    }
}
