<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una domanda frequente di un bando, con la risposta controllata da una persona.
 *
 * È del bando, non di chi l'ha scritta: resta anche senza la domanda di
 * partenza e senza la persona che l'ha controllata.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_program_id
 * @property int|null $grant_space_question_id
 * @property string $question
 * @property string $answer
 * @property bool $edited il testo non è più quello scritto dall'AI
 * @property array<int, array{number: int, kind: string, document_id: int, document: string, page: int, passage: string, verified: bool}> $citations
 * @property array<int, int> $official_document_ids i documenti ufficiali in vigore quando è stata controllata
 * @property int|null $checked_by
 * @property string $checked_by_name
 * @property Carbon $checked_at
 * @property-read GrantProgram|null $program
 */
class GrantFaq extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'grant_program_id', 'grant_space_question_id', 'question', 'answer', 'edited', 'citations',
        'official_document_ids', 'checked_by', 'checked_by_name', 'checked_at',
    ];

    protected function casts(): array
    {
        return ['edited' => 'boolean', 'citations' => 'array', 'official_document_ids' => 'array', 'checked_at' => 'datetime'];
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }
}
