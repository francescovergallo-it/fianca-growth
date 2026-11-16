<?php

namespace App\Services\Grants;

use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\InvestmentPlanItem;
use App\Models\InvestmentPlanVersion;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Piano investimenti e varianti.
 *
 * La regola che regge tutto: **il piano non si sovrascrive**. Una modifica
 * dopo la presentazione crea una VERSIONE nuova, e la precedente resta.
 *
 * Non è prudenza astratta. In rendicontazione va dimostrato lo scostamento
 * rispetto al piano approvato dall'ente; se l'unico piano a database fosse
 * l'ultimo modificato, quello scostamento sarebbe impossibile da calcolare, e
 * nessuno saprebbe più cosa conteneva la domanda presentata.
 */
class InvestmentPlanService
{
    /**
     * Crea la prima versione del piano, o una versione successiva.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    public function createVersion(
        GrantApplication $application,
        string $kind,
        array $items,
        User $actor,
        ?string $reason = null,
        string $source = InvestmentPlanVersion::SOURCE_MANUAL,
        bool $isDraft = false,
    ): InvestmentPlanVersion {
        // Una variante senza motivazione, a mesi di distanza, non si ricostruisce.
        if ($kind === InvestmentPlanVersion::KIND_VARIANT && trim((string) $reason) === '') {
            throw new RuntimeException(
                'Indica il motivo della variante: in rendicontazione va spiegato perché il piano è cambiato.'
            );
        }

        return DB::transaction(function () use (
            $application, $kind, $items, $actor, $reason, $source, $isDraft
        ): InvestmentPlanVersion {
            $next = (int) $application->planVersions()->max('version_number') + 1;

            $version = $application->planVersions()->create([
                'version_number' => $next,
                'kind' => $kind,
                'effective_from' => Carbon::today(),
                'reason' => $reason,
                'source' => $source,
                'is_draft' => $isDraft,
                // Una bozza non diventa il piano vigente finché qualcuno non
                // la conferma: altrimenti un'estrazione AI sbagliata
                // diventerebbe il riferimento della bussola.
                'is_current' => ! $isDraft,
                'created_by' => $actor->id,
            ]);

            $this->replaceItems($version, $items);

            if (! $isDraft) {
                $this->makeCurrent($version);
            }

            return $version->fresh() ?? $version;
        });
    }

    /**
     * Modifica le voci di una versione.
     *
     * Ammesso SOLO su bozze e sulla prima versione non ancora presentata: da
     * quando la domanda è partita, il piano si cambia con una variante.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    public function updateItems(InvestmentPlanVersion $version, array $items, User $actor): InvestmentPlanVersion
    {
        $application = $version->application;

        if ($application === null) {
            throw new RuntimeException('Versione senza pratica collegata.');
        }

        $locked = $application->submitted_at !== null && ! $version->is_draft;

        if ($locked) {
            throw new RuntimeException(
                'La domanda è già stata presentata: per modificare il piano crea una variante, '
                .'altrimenti si perde traccia di cosa era stato approvato.'
            );
        }

        return DB::transaction(function () use ($version, $items): InvestmentPlanVersion {
            $this->replaceItems($version, $items);

            return $version->fresh() ?? $version;
        });
    }

    /**
     * Conferma una bozza e la rende il piano vigente.
     */
    public function confirmDraft(InvestmentPlanVersion $version, User $actor): InvestmentPlanVersion
    {
        if (! $version->is_draft) {
            throw new RuntimeException('Questa versione non è una bozza.');
        }

        if ($version->items()->count() === 0) {
            throw new RuntimeException('La bozza non contiene voci: non si può confermare un piano vuoto.');
        }

        return DB::transaction(function () use ($version, $actor): InvestmentPlanVersion {
            $version->update([
                'is_draft' => false,
                'confirmed_by' => $actor->id,
                'confirmed_at' => Carbon::now(),
            ]);

            $this->makeCurrent($version);

            return $version->fresh() ?? $version;
        });
    }

    /**
     * Elimina una bozza non confermata.
     *
     * Solo le bozze: una versione confermata è un documento storico della
     * pratica.
     */
    public function discardDraft(InvestmentPlanVersion $version): void
    {
        if (! $version->is_draft) {
            throw new RuntimeException(
                'Solo le bozze si eliminano: una versione confermata fa parte della storia della pratica.'
            );
        }

        $version->delete();
    }

    /**
     * Rende questa versione quella su cui la bussola misura l'avanzamento.
     *
     * Una sola versione corrente per pratica: due renderebbero ambiguo ogni
     * confronto fra previsto e speso.
     */
    public function makeCurrent(InvestmentPlanVersion $version): void
    {
        DB::transaction(function () use ($version): void {
            InvestmentPlanVersion::query()
                ->where('grant_application_id', $version->grant_application_id)
                ->whereKeyNot($version->id)
                ->update(['is_current' => false]);

            $version->update(['is_current' => true]);
        });
    }

    /**
     * La versione su cui si misura l'avanzamento.
     *
     * Le bozze sono escluse: non sono un piano finché nessuno le conferma.
     */
    public function currentVersion(GrantApplication $application): ?InvestmentPlanVersion
    {
        return $application->planVersions()
            ->where('is_draft', false)
            ->current()
            ->with(['items.category', 'items.supplier'])
            ->first();
    }

    /**
     * Confronto fra due versioni, voce per capitolo.
     *
     * Serve a spiegare una variante: senza un confronto leggibile, «il piano è
     * cambiato» non dice a nessuno cosa è cambiato.
     *
     * @return array<int, array<string, mixed>>
     */
    public function compare(InvestmentPlanVersion $from, InvestmentPlanVersion $to): array
    {
        $fromTotals = $from->loadMissing('items')->totalsByCategory();
        $toTotals = $to->loadMissing('items')->totalsByCategory();

        $categoryIds = array_unique(array_merge(array_keys($fromTotals), array_keys($toTotals)));

        /** @var array<int, GrantExpenseCategory> $categories */
        $categories = GrantExpenseCategory::query()
            ->whereIn('id', $categoryIds)
            ->get()
            ->keyBy('id')
            ->all();

        $rows = [];

        foreach ($categoryIds as $categoryId) {
            $before = $fromTotals[$categoryId] ?? 0.0;
            $after = $toTotals[$categoryId] ?? 0.0;

            $rows[] = [
                'category_id' => $categoryId,
                'category_code' => $categories[$categoryId]->code ?? '—',
                'category_name' => $categories[$categoryId]->name ?? 'Capitolo rimosso',
                'before' => $before,
                'after' => $after,
                'delta' => $after - $before,
            ];
        }

        usort($rows, fn (array $a, array $b): int => $a['category_code'] <=> $b['category_code']);

        return $rows;
    }

    /**
     * Trova o crea un fornitore, deduplicando per partita IVA.
     *
     * Usato anche dall'import delle fatture elettroniche: senza deduplica, la
     * stessa azienda comparirebbe tre volte perché la ragione sociale in XML
     * è scritta ogni volta un po' diversa.
     *
     * @param  array<string, mixed>  $data
     */
    public function findOrCreateSupplier(int $clientId, array $data, ?User $actor = null): Supplier
    {
        $vat = Supplier::normalizeVatNumber(
            isset($data['vat_number']) && is_scalar($data['vat_number'])
                ? (string) $data['vat_number']
                : null
        );

        if ($vat !== null) {
            $existing = Supplier::query()
                ->where('client_id', $clientId)
                ->where('vat_number', $vat)
                ->first();

            if ($existing !== null) {
                // Il nome più completo vince: le fatture a volte riportano
                // solo una sigla.
                $incoming = trim((string) ($data['name'] ?? ''));

                if ($incoming !== '' && mb_strlen($incoming) > mb_strlen($existing->name)) {
                    $existing->update(['name' => $incoming]);
                }

                return $existing;
            }
        }

        return Supplier::query()->create([
            'tenant_id' => $data['tenant_id'] ?? 'default',
            'client_id' => $clientId,
            'name' => trim((string) ($data['name'] ?? 'Fornitore senza nome')),
            'vat_number' => $vat,
            'fiscal_code' => $data['fiscal_code'] ?? null,
            'country' => $data['country'] ?? 'IT',
            'address' => $data['address'] ?? null,
            'city' => $data['city'] ?? null,
            'province' => $data['province'] ?? null,
            'postal_code' => $data['postal_code'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'source' => $data['source'] ?? Supplier::SOURCE_MANUAL,
            'created_by' => $actor?->id,
        ]);
    }

    /**
     * Sostituisce le voci di una versione.
     *
     * Qui la cancellazione è lecita: le voci appartengono alla versione, e la
     * versione precedente — con le sue voci — resta intatta.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function replaceItems(InvestmentPlanVersion $version, array $items): void
    {
        $version->items()->delete();

        foreach (array_values($items) as $index => $row) {
            $categoryId = isset($row['grant_expense_category_id'])
                ? (int) $row['grant_expense_category_id']
                : 0;

            $description = trim((string) ($row['description'] ?? ''));

            if ($categoryId <= 0 || $description === '') {
                continue;
            }

            InvestmentPlanItem::query()->create([
                'investment_plan_version_id' => $version->id,
                'grant_expense_category_id' => $categoryId,
                'description' => $description,
                'planned_amount' => is_numeric($row['planned_amount'] ?? null)
                    ? (float) $row['planned_amount']
                    : 0.0,
                'supplier_id' => isset($row['supplier_id']) && $row['supplier_id'] !== ''
                    ? (int) $row['supplier_id']
                    : null,
                'quote_reference' => $this->nullableString($row['quote_reference'] ?? null),
                'quote_document_id' => isset($row['quote_document_id']) && $row['quote_document_id'] !== ''
                    ? (int) $row['quote_document_id']
                    : null,
                'expected_invoice_date' => $this->nullableString($row['expected_invoice_date'] ?? null),
                'notes' => $this->nullableString($row['notes'] ?? null),
                'sort_order' => (int) ($row['sort_order'] ?? $index),
            ]);
        }
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }
}
