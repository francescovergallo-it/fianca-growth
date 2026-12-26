<?php

namespace App\Services\Documents;

use App\Models\ClientDocument;
use App\Models\GrantApplication;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Di quale pratica è un documento dell'archivio.
 *
 * Il documento appartiene all'azienda: la pratica si ricava da dove è stato
 * collegato. Un'azienda con due bandi ha due domande e due concessioni, e
 * prendere «l'ultima caricata» darebbe a una pratica i dati dell'altra.
 */
class PracticeDocuments
{
    /**
     * @param  array<int, int>  $ids
     * @return array<int, list<int>> documento => pratiche
     */
    public function applicationsOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $links = collect()
            ->merge(DB::table('client_documents')->join('import_batches', 'import_batches.id', '=', 'client_documents.import_batch_id')
                ->whereIn('client_documents.id', $ids)->get(['client_documents.id as document', 'import_batches.grant_application_id as application']))
            ->merge(DB::table('grant_application_documents')
                ->whereIn('client_document_id', $ids)->get(['client_document_id as document', 'grant_application_id as application']))
            ->merge(DB::table('grant_applications')
                ->whereIn('grant_document_id', $ids)->get(['grant_document_id as document', 'id as application']))
            ->merge(DB::table('document_requests')
                ->whereIn('fulfilled_document_id', $ids)->get(['fulfilled_document_id as document', 'grant_application_id as application']))
            ->merge(DB::table('procurement_documents')->join('procurements', 'procurements.id', '=', 'procurement_documents.procurement_id')
                ->whereIn('procurement_documents.client_document_id', $ids)
                ->get(['procurement_documents.client_document_id as document', 'procurements.grant_application_id as application']))
            ->merge(DB::table('supplier_releases')->join('procurements', 'procurements.id', '=', 'supplier_releases.procurement_id')
                ->whereIn('supplier_releases.signed_document_id', $ids)
                ->get(['supplier_releases.signed_document_id as document', 'procurements.grant_application_id as application']))
            ->merge(DB::table('expense_payments')->join('expenses', 'expenses.id', '=', 'expense_payments.expense_id')
                ->whereIn('expense_payments.proof_document_id', $ids)
                ->get(['expense_payments.proof_document_id as document', 'expenses.grant_application_id as application']));

        return $links->filter(fn (object $link): bool => $link->application !== null)
            ->groupBy('document')
            ->map(fn (Collection $rows): array => $rows->map(fn (object $link): int => (int) $link->application)->unique()->values()->all())
            ->all();
    }

    /**
     * I documenti di questi tipi che possono essere di questa pratica: i suoi,
     * poi quelli che non sono di nessuna. Quelli di un'altra restano fuori.
     *
     * @param  array<int, string>  $codes
     * @return Collection<int, array{document: ClientDocument, tied: bool}>
     */
    public function candidates(GrantApplication $application, array $codes): Collection
    {
        $documents = ClientDocument::query()
            ->where('client_id', $application->client_id)
            ->whereHas('documentType', fn ($query) => $query->whereIn('code', $codes))
            ->where('verification_status', '!=', ClientDocument::VERIFICATION_REJECTED)
            ->with('documentType')
            ->latest('id')
            ->get();
        $links = $this->applicationsOf($documents->modelKeys());

        return $documents->toBase()
            ->map(fn (ClientDocument $document): array => [
                'document' => $document,
                'tied' => in_array($application->id, $links[$document->id] ?? [], true),
            ])
            ->filter(fn (array $row): bool => $row['tied'] || ($links[$row['document']->id] ?? []) === [])
            ->sortByDesc('tied')
            ->values();
    }

    /**
     * Il documento di questa pratica, se non c'è da scegliere: il suo, oppure
     * l'unico possibile quando l'azienda ha una pratica sola.
     */
    public function pick(GrantApplication $application, string $code): ?ClientDocument
    {
        $others = GrantApplication::query()
            ->where('client_id', $application->client_id)->whereKeyNot($application->id)->exists();

        if (! $others) {
            return ClientDocument::query()
                ->where('client_id', $application->client_id)
                ->whereHas('documentType', fn ($query) => $query->where('code', $code))
                ->latest('id')
                ->first();
        }

        return $this->candidates($application, [$code])->firstWhere('tied', true)['document'] ?? null;
    }
}
