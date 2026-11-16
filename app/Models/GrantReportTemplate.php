<?php

namespace App\Models;

use App\Enums\GrantPhase;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modello di export per la rendicontazione.
 *
 * `grant_program_id` nullable: un modello senza bando è generico e vale per
 * tutti, perché molti enti chiedono lo stesso formato.
 *
 * `filename_convention` sta qui e non in configurazione globale perché ogni
 * ente ne pretende una sua. Rinominare ottanta allegati a mano perché la
 * convenzione era sbagliata è il lavoro che questa colonna evita.
 *
 * @property int $id
 * @property int|null $grant_program_id
 * @property string $name
 * @property string $format
 * @property GrantPhase|null $phase
 * @property string|null $template_path
 * @property string|null $filename_convention
 * @property array<int, string>|null $placeholders
 * @property string|null $notes
 * @property bool $is_active
 */
class GrantReportTemplate extends Model
{
    use HasFactory;

    public const FORMAT_XLSX = 'xlsx';

    public const FORMAT_CSV = 'csv';

    public const FORMAT_DOCX = 'docx';

    protected $fillable = [
        'grant_program_id',
        'name',
        'format',
        'phase',
        'template_path',
        'filename_convention',
        'placeholders',
        'notes',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'phase' => GrantPhase::class,
            'placeholders' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    /**
     * Segnaposto disponibili nella convenzione di denominazione.
     *
     * Dichiarati qui e non liberi: un segnaposto inventato produrrebbe nomi
     * file con `{qualcosa}` dentro, e l'ente li rifiuterebbe.
     *
     * @return array<string, string>
     */
    public static function availablePlaceholders(): array
    {
        return [
            'capitolo' => 'Codice del capitolo di spesa',
            'fornitore' => 'Nome del fornitore',
            'numero_fattura' => 'Numero della fattura',
            'data' => 'Data della fattura (AAAAMMGG)',
            'importo' => 'Importo rendicontato, senza separatori',
            'progressivo' => 'Numero progressivo nello ZIP',
            'pratica' => 'Codice della pratica',
            'cup' => 'CUP della pratica',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function formatOptions(): array
    {
        return [
            self::FORMAT_XLSX => 'Foglio di calcolo (XLSX)',
            self::FORMAT_CSV => 'CSV',
            self::FORMAT_DOCX => 'Documento Word (DOCX)',
        ];
    }

    /**
     * Modelli applicabili a un bando: i suoi, più quelli generici.
     *
     * @param  Builder<GrantReportTemplate>  $query
     */
    #[Scope]
    protected function forProgram(Builder $query, ?int $programId): void
    {
        $query->where('is_active', true)
            ->where(function (Builder $inner) use ($programId): void {
                $inner->whereNull('grant_program_id');

                if ($programId !== null) {
                    $inner->orWhere('grant_program_id', $programId);
                }
            })
            // I modelli specifici del bando prima di quelli generici.
            ->orderByRaw('CASE WHEN grant_program_id IS NULL THEN 1 ELSE 0 END')
            ->orderBy('name');
    }
}
