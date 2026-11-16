<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * La decisione di una persona su un testo, in una versione precisa.
 *
 * Tre dati, e sono i tre che il committente ha chiesto: **quando**, **quale
 * versione**, **chi**. Il riferimento è alla riga del testo, non al suo slug:
 * così la versione è implicita e non può essere riscritta sotto
 * l'accettazione.
 *
 * Anche il rifiuto si registra. Un rifiuto non memorizzato riporta la domanda
 * a ogni accesso, e una domanda ripetuta dopo un no è una pressione.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $client_area_text_id
 * @property int $user_id
 * @property int $client_id
 * @property string $decision
 * @property Carbon $decided_at
 */
class ClientAreaTextAcceptance extends Model
{
    use BelongsToTenant;

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    protected $fillable = [
        'tenant_id',
        'client_area_text_id',
        'user_id',
        'client_id',
        'decision',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ClientAreaText, $this> */
    public function text(): BelongsTo
    {
        return $this->belongsTo(ClientAreaText::class, 'client_area_text_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isAccepted(): bool
    {
        return $this->decision === self::ACCEPTED;
    }
}
