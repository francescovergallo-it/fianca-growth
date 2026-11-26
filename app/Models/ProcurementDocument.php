<?php

namespace App\Models;

use App\Enums\ProcurementDocumentRole;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un documento dentro un acquisto, con il suo ruolo.
 *
 * Il tipo dice che cos'e' il file, il ruolo dice a che serve qui: la stessa
 * fattura e' «acconto» su un acquisto e «unica» su un altro. Il ciclo
 * documentale ragiona sui ruoli, perche' «manca il saldo» non si deduce da
 * «ci sono due fatture».
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $procurement_id
 * @property int $client_document_id
 * @property ProcurementDocumentRole $role
 * @property string|null $notes
 */
class ProcurementDocument extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'procurement_id',
        'client_document_id',
        'role',
        'notes',
        'attached_by',
    ];

    protected function casts(): array
    {
        return [
            'role' => ProcurementDocumentRole::class,
        ];
    }

    /** @return BelongsTo<Procurement, $this> */
    public function procurement(): BelongsTo
    {
        return $this->belongsTo(Procurement::class);
    }

    /** @return BelongsTo<ClientDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(ClientDocument::class, 'client_document_id');
    }

    /**
     * Il tenant si deriva dall'acquisto: `procurement_id` non e' fra le
     * colonne che il trait sa risalire da se'.
     */
    protected static function booted(): void
    {
        static::creating(function (self $riga): void {
            if (blank($riga->tenant_id) && filled($riga->procurement_id)) {
                $tenant = Procurement::withoutTenancy()
                    ->whereKey($riga->procurement_id)
                    ->value('tenant_id');

                if (filled($tenant)) {
                    $riga->tenant_id = (string) $tenant;
                }
            }
        });
    }

    /**
     * La data che conta per il controllo dell'effetto incentivazione.
     *
     * Per l'accettazione del preventivo e' la data di ACCETTAZIONE, non quella
     * del preventivo: il preventivo puo' essere datato prima della domanda,
     * l'accettazione no. Finche' il campo dedicato non esiste (fase 3) si usa
     * la data del documento, e la pagina dichiara quale data sta guardando.
     */
    public function relevantDate(): ?Carbon
    {
        return $this->document?->document_date;
    }
}
