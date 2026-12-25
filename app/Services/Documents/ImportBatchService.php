<?php

namespace App\Services\Documents;

use App\Models\ClientDocument;
use App\Models\GrantApplication;
use App\Models\ImportBatch;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Il ciclo di un import: aperto, poi confermato oppure annullato.
 *
 * L'annullamento è la parte delicata, e la regola è una: **o annulla tutto, o
 * non annulla niente, e dice perché**. Un annullamento parziale lascerebbe in
 * archivio una parte dei documenti con l'aria di un archivio pulito — e
 * chi l'ha lanciato ci crederebbe.
 *
 * Per questo, prima di toccare qualcosa, si cerca se uno dei documenti è già
 * **usato**: allegato a un acquisto, collegato a un requisito della pratica,
 * citato da un pagamento, da un'integrazione, da un titolo tecnico. Le tabelle
 * che lo possono citare non sono scritte qui a mano: si leggono dallo schema
 * (ogni foreign key verso `client_documents`). Un elenco scritto a mano
 * invecchierebbe alla prima tabella nuova, e l'annullamento cancellerebbe un
 * documento in uso senza accorgersene.
 */
class ImportBatchService
{
    public function __construct(private readonly ClientDocumentService $documents) {}

    public function open(GrantApplication $pratica, string $origine, string $etichetta, ?User $attore): ImportBatch
    {
        return ImportBatch::query()->create([
            'grant_application_id' => $pratica->id,
            'source' => $origine,
            'source_label' => mb_substr($etichetta, 0, 500),
            'created_by' => $attore?->id,
        ]);
    }

    public function recordCounts(ImportBatch $import, int $importati, int $saltati): ImportBatch
    {
        $import->update(['files_imported' => $importati, 'files_skipped' => $saltati]);

        return $import;
    }

    public function confirm(ImportBatch $import, User $attore): ImportBatch
    {
        if (! $import->isPending()) {
            throw new RuntimeException(sprintf(
                'L\'import è già «%s»: si conferma solo un import da confermare.',
                $import->statusLabel()
            ));
        }

        $import->update([
            'status' => ImportBatch::STATUS_CONFIRMED,
            'confirmed_by' => $attore->id,
            'confirmed_at' => Carbon::now(),
        ]);

        return $import->refresh();
    }

    /**
     * I documenti dell'import che qualcosa sta già usando.
     *
     * @return array<int, array{document_id: int, title: string, used_by: array<int, string>}>
     */
    public function documentsInUse(ImportBatch $import): array
    {
        $ids = ClientDocument::query()
            ->where('import_batch_id', $import->id)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($ids === []) {
            return [];
        }

        $usi = [];

        foreach ($this->riferimentiAiDocumenti() as [$tabella, $colonna]) {
            $righe = DB::table($tabella)
                ->whereIn($colonna, $ids)
                ->pluck($colonna);

            foreach ($righe as $id) {
                $usi[(int) $id][] = $this->descriviUso($tabella);
            }
        }

        if ($usi === []) {
            return [];
        }

        $titoli = ClientDocument::query()
            ->whereIn('id', array_keys($usi))
            ->pluck('title', 'id');

        $risultato = [];

        foreach ($usi as $id => $dove) {
            $risultato[] = [
                'document_id' => $id,
                'title' => (string) ($titoli[$id] ?? '#'.$id),
                'used_by' => array_values(array_unique($dove)),
            ];
        }

        return $risultato;
    }

    /**
     * Annulla l'import: elimina (in modo reversibile) i documenti che ha
     * portato.
     *
     * @return int quanti documenti sono stati eliminati
     */
    public function cancel(ImportBatch $import, User $attore, ?string $nota = null): int
    {
        if (! $import->isPending()) {
            throw new RuntimeException(sprintf(
                'L\'import è «%s»: si annulla solo prima della conferma. Dopo, i documenti '
                .'sono lavoro di qualcuno e si tolgono dall\'archivio uno per uno.',
                $import->statusLabel()
            ));
        }

        $inUso = $this->documentsInUse($import);

        if ($inUso !== []) {
            throw new RuntimeException(sprintf(
                'L\'import non si annulla: %d documenti sono già usati (%s). Staccali prima, '
                .'oppure conferma l\'import. Annullarne solo una parte lascerebbe un archivio '
                .'che sembra pulito e non lo è.',
                count($inUso),
                implode('; ', array_map(
                    fn (array $u): string => $u['title'].' → '.implode(', ', $u['used_by']),
                    array_slice($inUso, 0, 5)
                )).(count($inUso) > 5 ? '; …' : '')
            ));
        }

        return DB::transaction(function () use ($import, $attore, $nota): int {
            $documenti = ClientDocument::query()
                ->where('import_batch_id', $import->id)
                ->orderByDesc('id')
                ->get();

            /*
             * Uno per uno, dal più recente, attraverso il servizio.
             *
             * Il servizio registra l'audit di ogni eliminazione e rimette
             * corrente la versione precedente quando serve: un `delete()` di
             * massa salterebbe entrambe le cose, e il cliente si vedrebbe
             * chiedere di nuovo una visura che in archivio c'è.
             */
            foreach ($documenti as $documento) {
                $this->documents->delete($documento, $attore);
            }

            $import->update([
                'status' => ImportBatch::STATUS_CANCELLED,
                'cancelled_by' => $attore->id,
                'cancelled_at' => Carbon::now(),
                'cancel_note' => $nota,
            ]);

            return $documenti->count();
        });
    }

    /**
     * Ogni colonna del database che punta a `client_documents`.
     *
     * Letta dallo schema, non scritta a mano: è il punto dell'intera classe.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function riferimentiAiDocumenti(): array
    {
        $riferimenti = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $tabella) {
            foreach (Schema::getForeignKeys($tabella) as $chiave) {
                if (($chiave['foreign_table'] ?? null) !== 'client_documents') {
                    continue;
                }

                /*
                 * Il versionamento dei documenti stessi non è un «uso».
                 *
                 * `client_documents.supersedes_id` punta alla versione
                 * precedente: è la storia del documento, e il servizio di
                 * eliminazione la sa già gestire.
                 */
                if ($tabella === 'client_documents') {
                    continue;
                }

                foreach ($chiave['columns'] as $colonna) {
                    $riferimenti[] = [$tabella, $colonna];
                }
            }
        }

        return $riferimenti;
    }

    private function descriviUso(string $tabella): string
    {
        return match ($tabella) {
            'procurement_documents' => 'allegato a un acquisto',
            'grant_application_documents' => 'collegato a un requisito della pratica',
            'expense_payments' => 'prova di un pagamento',
            'integration_requests', 'integration_request_items' => 'usato in una richiesta d\'integrazione',
            'grant_application_technical_requirements' => 'usato in un titolo tecnico',
            'lease_instalments' => 'fonte del piano canoni',
            'supplier_releases' => 'usato in una liberatoria',
            'document_intake_files' => 'confermato da «Documenti da riconoscere»',
            'mandates', 'delegations' => 'usato in un mandato o una delega',
            default => 'usato in «'.$tabella.'»',
        };
    }
}
