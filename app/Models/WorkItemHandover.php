<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un passaggio di consegna: chi aveva cosa, quando, e perche' e' passato.
 *
 * Una tabella e non una colonna sull'attivita': un passaggio di consegna
 * senza storico e' solo un cambio di nome, e la domanda che si fa dopo -
 * «chi ci stava lavorando a marzo?» - resta senza risposta.
 *
 * @property int $id
 * @property int $work_item_id
 * @property int|null $from_user_id
 * @property int|null $to_user_id
 * @property string|null $reason
 */
class WorkItemHandover extends Model
{
    protected $fillable = [
        'work_item_id',
        'from_user_id',
        'to_user_id',
        'performed_by',
        'reason',
    ];

    /** @return BelongsTo<WorkItem, $this> */
    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class);
    }

    /** @return BelongsTo<User, $this> */
    public function from(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function to(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }
}
