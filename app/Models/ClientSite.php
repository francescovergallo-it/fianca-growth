<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $client_id
 * @property string|null $region
 * @property string|null $ateco_code
 * @property string|null $availability_title
 * @property \Illuminate\Support\Carbon|null $availability_starts_at
 * @property \Illuminate\Support\Carbon|null $availability_ends_at
 */
class ClientSite extends Model
{
    use HasFactory;

    protected $fillable = [
        'client_id',
        'name',
        'address',
        'city',
        'province',

        /*
         * La regione: il campo che rende possibile il match regionale.
         *
         * Dichiarata e non dedotta dalla provincia: la deduzione funziona
         * finche' la provincia e' nella mappa di conversione, e le unita'
         * locali stanno spesso dove la mappa non arriva.
         */
        'region',

        // Un'attivita' non prevalente sull'azienda puo' esserlo sull'unita'.
        'ateco_code',
        'ateco_description',
        'site_use',

        /*
         * Titolo di disponibilita' con le date.
         *
         * Un contratto d'affitto che scade prima della fine
         * dell'investimento e' un problema di ammissibilita', e lo si scopre
         * in istruttoria se non sta scritto da nessuna parte.
         */
        'availability_title',
        'availability_starts_at',
        'availability_ends_at',
        'availability_document_id',

        'is_headquarters',
        'employees_count',
        'services_offered',
        'notes',
    ];

    /**
     * Titoli di disponibilita' ammessi.
     *
     * @var array<string, string>
     */
    public const AVAILABILITY_TITLES = [
        'proprieta' => 'Proprietà',
        'affitto' => 'Locazione',
        'comodato' => 'Comodato',
        'leasing' => 'Leasing immobiliare',
        'altro' => 'Altro',
    ];

    /**
     * Destinazioni d'uso.
     *
     * @var array<string, string>
     */
    public const SITE_USES = [
        'produzione' => 'Produzione',
        'deposito' => 'Deposito',
        'uffici' => 'Uffici',
        'negozio' => 'Punto vendita',
        'laboratorio' => 'Laboratorio',
        'altro' => 'Altro',
    ];

    protected function casts(): array
    {
        return [
            'is_headquarters' => 'boolean',
            'availability_starts_at' => 'date',
            'availability_ends_at' => 'date',
        ];
    }

    /**
     * La disponibilita' dell'immobile scade prima della data indicata.
     *
     * Serve a confrontarla con la fine prevista dell'investimento: un
     * contratto che finisce prima rende la spesa inammissibile, e la domanda
     * «fino a quando avete la disponibilita'» arriva sempre dall'ente.
     */
    public function availabilityEndsBefore(?Carbon $date): bool
    {
        if ($date === null || $this->availability_ends_at === null) {
            return false;
        }

        return $this->availability_ends_at->lt($date);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function processes(): HasMany
    {
        return $this->hasMany(ProcessMap::class, 'site_id');
    }

    public function timeEntries(): HasMany
    {
        return $this->hasMany(TimeEntry::class, 'site_id');
    }
}
