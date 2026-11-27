<?php

namespace App\Services\Documents\Import;

use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\Documents\ImportBatchService;
use App\Services\Grants\InvestmentPlanService;
use App\Services\Grants\MatchingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * L'import guidato di una pratica già gestita (§11.4): domanda → piano →
 * documenti → verifica.
 *
 * I passi si CALCOLANO dai dati, ogni volta: «piano fatto» vuol dire che c'è un
 * piano confermato, non che qualcuno ha spuntato una casella. Si salva solo la
 * chiusura, con nome e data.
 *
 * La chiusura conferma insieme gli import ancora da confermare: è il momento
 * oltre il quale non si annulla più, e un import rimasto «da confermare» dopo
 * la chiusura della pratica sarebbe annullabile su documenti che nel frattempo
 * qualcuno ha cominciato a usare.
 */
class PracticeImportProgress
{
    public function __construct(
        private readonly InvestmentPlanService $plans,
        private readonly MatchingService $matching,
        private readonly ImportBatchService $imports,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(GrantApplication $pratica): array
    {
        $domanda = $this->domanda($pratica);
        $piano = $this->plans->currentVersion($pratica);

        $import = ImportBatch::query()
            ->where('grant_application_id', $pratica->id)
            ->where('status', '!=', ImportBatch::STATUS_CANCELLED)
            ->get();

        $daConfermare = $import->where('status', ImportBatch::STATUS_PENDING)->count();
        $documenti = (int) $import->sum('files_imported');

        $coda = count($this->matching->pendingQueue($pratica->id));
        $acquisti = $pratica->procurements()->count();

        $passi = [
            [
                'key' => 'domanda',
                'label' => 'Domanda presentata',
                'done' => $domanda !== null,
                'detail' => $domanda !== null
                    ? sprintf('In archivio: «%s».', $domanda->title)
                    : 'Carica in archivio la domanda presentata (tipo «Domanda presentata»).',
            ],
            [
                'key' => 'piano',
                'label' => 'Piano degli investimenti',
                'done' => $piano !== null,
                'detail' => $piano !== null
                    ? sprintf('Piano confermato con %d voci.', $piano->items->count())
                    : 'Importa il piano dalla domanda e confermalo: una bozza non conta.',
            ],
            [
                'key' => 'documenti',
                'label' => 'Documenti',
                'done' => $import->isNotEmpty(),
                'detail' => $import->isEmpty()
                    ? 'Nessun import di documenti: dal dossier, scheda «Import», oppure dal comando.'
                    : sprintf(
                        '%d import, %d documenti%s.',
                        $import->count(),
                        $documenti,
                        $daConfermare > 0 ? sprintf(', %d da confermare', $daConfermare) : ''
                    ),
            ],
            [
                'key' => 'verifica',
                'label' => 'Verifica',

                /*
                 * La verifica è fatta quando non resta niente da abbinare e
                 * c'è almeno un acquisto. Una pratica senza acquisti con la
                 * coda vuota non è verificata: non c'è niente da verificare,
                 * e «fatto» sarebbe falso.
                 */
                'done' => $acquisti > 0 && $coda === 0,
                'detail' => match (true) {
                    $acquisti === 0 => 'Nessun acquisto registrato nel dossier.',
                    $coda > 0 => sprintf('%d righe di fattura ancora da abbinare.', $coda),
                    default => sprintf('%d acquisti, nessuna riga da abbinare.', $acquisti),
                },
            ],
        ];

        $tuttiFatti = collect($passi)->every(fn (array $p): bool => $p['done']);

        return [
            'steps' => $passi,
            'completed_steps' => collect($passi)->where('done', true)->count(),
            'can_complete' => $tuttiFatti && $pratica->import_completed_at === null,
            'pending_batches' => $daConfermare,
            'completed_at' => $pratica->import_completed_at?->toDateTimeString(),
            'completed_by' => $pratica->import_completed_by === null
                ? null
                : User::query()->whereKey($pratica->import_completed_by)->value('name'),
        ];
    }

    /**
     * Chiude l'import della pratica.
     *
     * @return int quanti import sono stati confermati insieme alla chiusura
     */
    public function complete(GrantApplication $pratica, User $attore): int
    {
        if ($pratica->import_completed_at !== null) {
            throw new RuntimeException('L\'import di questa pratica è già stato chiuso.');
        }

        $stato = $this->for($pratica);

        if (! $stato['can_complete']) {
            $mancanti = collect($stato['steps'])
                ->reject(fn (array $p): bool => $p['done'])
                ->map(fn (array $p): string => $p['label'].' ('.$p['detail'].')')
                ->implode('; ');

            throw new RuntimeException('L\'import non si chiude: manca ancora '.$mancanti);
        }

        return DB::transaction(function () use ($pratica, $attore): int {
            $confermati = 0;

            $daConfermare = ImportBatch::query()
                ->where('grant_application_id', $pratica->id)
                ->where('status', ImportBatch::STATUS_PENDING)
                ->get();

            foreach ($daConfermare as $import) {
                $this->imports->confirm($import, $attore);
                $confermati++;
            }

            $pratica->update([
                'import_completed_at' => Carbon::now(),
                'import_completed_by' => $attore->id,
            ]);

            return $confermati;
        });
    }

    private function domanda(GrantApplication $pratica): ?ClientDocument
    {
        $tipo = DocumentType::query()->where('code', 'domanda_presentata')->value('id');

        if ($tipo === null) {
            return null;
        }

        return ClientDocument::query()
            ->where('client_id', $pratica->client_id)
            ->where('document_type_id', $tipo)
            ->latest('id')
            ->first();
    }
}
