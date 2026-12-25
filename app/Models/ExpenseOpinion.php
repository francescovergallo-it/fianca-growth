<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * La domanda del cliente su una spesa, con la bozza di risposta dello studio.
 *
 * Il cliente non vede niente di questa tabella: solo la conversazione.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $message_thread_id
 * @property int $grant_application_id
 * @property int|null $grant_program_id
 * @property int|null $expense_id
 * @property string|null $draft
 * @property list<array{label: string, text: string, document_id: int|null, page: int|null}>|null $sources
 * @property string|null $drafted_with
 * @property Carbon|null $drafted_at
 * @property int|null $answered_by
 * @property Carbon|null $answered_at
 * @property string|null $program_note
 * @property string|null $program_note_status
 * @property int|null $program_note_by
 * @property-read MessageThread|null $thread
 * @property-read GrantApplication|null $application
 * @property-read GrantProgram|null $program
 * @property-read Expense|null $expense
 * @property-read User|null $noteAuthor
 */
class ExpenseOpinion extends Model
{
    use BelongsToTenant;

    public const WITH_RULES = 'regole';

    public const NOTE_PROPOSED = 'proposta';

    public const NOTE_ADDED = 'aggiunta';

    public const NOTE_DISCARDED = 'scartata';

    protected $fillable = [
        'tenant_id', 'message_thread_id', 'grant_application_id', 'grant_program_id', 'expense_id', 'draft', 'sources', 'drafted_with',
        'drafted_at', 'answered_by', 'answered_at', 'program_note', 'program_note_status', 'program_note_by',
    ];

    protected function casts(): array
    {
        return ['sources' => 'array', 'drafted_at' => 'datetime', 'answered_at' => 'datetime'];
    }

    /** @return BelongsTo<MessageThread, $this> */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(MessageThread::class, 'message_thread_id');
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    /** @return BelongsTo<Expense, $this> */
    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    /** @return BelongsTo<User, $this> */
    public function noteAuthor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'program_note_by');
    }
}
