<?php

namespace App\Services\Grants;

use App\Enums\VariationRequestStatus;
use App\Models\Expense;
use App\Models\ExpenseLineAllocation;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\InvestmentPlanItem;
use App\Models\InvestmentPlanVersion;
use App\Models\Procurement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VariationRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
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
        // Una bozza può aspettare: il motivo si scrive alla conferma.
        if (! $isDraft) {
            $this->assertCanBecomeCurrent($application, $kind, $reason);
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

            $origini = $this->replaceItems($version, $items);

            if (! $isDraft) {
                $this->makeCurrent($version);
                $this->relinkFromOtherVersions($version, $origini);
            }

            return $version->fresh() ?? $version;
        });
    }

    /**
     * Un «Presentato» dopo la presentazione, o un secondo «Ammesso», farebbero
     * sparire il piano su cui l'ente ha deciso: da lì in poi solo varianti.
     */
    private function assertCanBecomeCurrent(GrantApplication $application, string $kind, ?string $reason): void
    {
        if ($kind === InvestmentPlanVersion::KIND_VARIANT) {
            if (trim((string) $reason) === '') {
                throw new RuntimeException(
                    'Indica il motivo della variante: in rendicontazione va spiegato perché il piano è cambiato.'
                );
            }

            return;
        }

        $confirmed = $application->planVersions()->where('is_draft', false);

        if ($kind === InvestmentPlanVersion::KIND_SUBMITTED && $application->submitted_at !== null && (clone $confirmed)->exists()) {
            throw new RuntimeException('La domanda è già stata presentata: per cambiare il piano crea una variante.');
        }

        if ($kind === InvestmentPlanVersion::KIND_ADMITTED && (clone $confirmed)->where('kind', $kind)->exists()) {
            throw new RuntimeException('Il piano ammesso c\'è già: per cambiarlo crea una variante.');
        }
    }

    /** Si corregge una bozza, o il piano vigente finché la domanda non è partita. */
    public function isEditable(InvestmentPlanVersion $version): bool
    {
        return $version->is_draft
            || ($version->is_current
                && $version->kind === InvestmentPlanVersion::KIND_SUBMITTED
                && $version->application?->submitted_at === null);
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
        if ($version->application === null) {
            throw new RuntimeException('Versione senza pratica collegata.');
        }

        if (! $this->isEditable($version)) {
            throw new RuntimeException(
                'Questa versione del piano non si modifica più: per cambiarlo crea una variante, '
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
     *
     * Tipo e motivo si possono decidere adesso: chi importa un foglio non
     * sempre lo sa già.
     */
    public function confirmDraft(
        InvestmentPlanVersion $version,
        User $actor,
        ?string $kind = null,
        ?string $reason = null,
    ): InvestmentPlanVersion {
        if (! $version->is_draft) {
            throw new RuntimeException('Questa versione non è una bozza.');
        }

        if ($version->items()->count() === 0) {
            throw new RuntimeException('La bozza non contiene voci: non si può confermare un piano vuoto.');
        }

        $kind ??= $version->kind;
        $reason = trim((string) $reason) === '' ? $version->reason : trim((string) $reason);

        if ($version->application === null) {
            throw new RuntimeException('Versione senza pratica collegata.');
        }

        $this->assertCanBecomeCurrent($version->application, $kind, $reason);

        return DB::transaction(function () use ($version, $actor, $kind, $reason): InvestmentPlanVersion {
            $version->update([
                'kind' => $kind,
                'reason' => $reason,
                'is_draft' => false,
                'confirmed_by' => $actor->id,
                'confirmed_at' => Carbon::now(),
            ]);

            $this->makeCurrent($version);
            $this->relinkFromOtherVersions($version, $version->items()->whereNotNull('previous_item_id')->pluck('previous_item_id', 'id')->all());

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
     * Le voci vecchie si cancellano per ultime: prima, ciò che era collegato a
     * loro passa alle nuove. Al contrario, il database scollegherebbe le spese
     * da solo e nessuno saprebbe più a quale voce appartenevano.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, int> voce nuova => voce da cui è stata copiata
     */
    private function replaceItems(InvestmentPlanVersion $version, array $items): array
    {
        $vecchie = $version->items()->get();
        $origini = [];

        // Un id estraneo alla pratica non vale come provenienza.
        $previous = array_filter(array_column($items, 'previous_item_id'), is_numeric(...));
        $known = $previous === [] ? [] : InvestmentPlanItem::query()->whereKey($previous)
            ->whereHas('version', fn ($query) => $query->where('grant_application_id', $version->grant_application_id))
            ->pluck('previous_item_id', 'id')->all();

        foreach (array_values($items) as $index => $row) {
            $categoryId = isset($row['grant_expense_category_id'])
                ? (int) $row['grant_expense_category_id']
                : 0;

            $description = trim((string) ($row['description'] ?? ''));

            if ($categoryId <= 0 || $description === '') {
                continue;
            }

            $origine = is_numeric($row['previous_item_id'] ?? null) && array_key_exists((int) $row['previous_item_id'], $known)
                ? (int) $row['previous_item_id']
                : null;

            $voce = InvestmentPlanItem::query()->create([
                'investment_plan_version_id' => $version->id,
                // Correggendo la stessa versione la provenienza resta quella di prima.
                'previous_item_id' => $origine !== null && $vecchie->contains('id', $origine) ? $known[$origine] : $origine,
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

            if ($origine !== null) {
                $origini[(int) $voce->id] = $origine;
            }
        }

        if ($vecchie->isNotEmpty()) {
            $nuove = $version->items()->whereKeyNot($vecchie->modelKeys())->get();

            $this->relink($vecchie, $nuove, $origini);
            InvestmentPlanItem::query()->whereKey($vecchie->modelKeys())->delete();
        }

        return $origini;
    }

    /**
     * Porta sulla versione vigente ciò che era collegato alle precedenti.
     *
     * Una versione nuova ha voci nuove. Senza questo passaggio le fatture
     * restano appese al piano vecchio: la bussola mostra le voci vigenti come
     * mai fatturate e chiede documenti che ci sono già.
     *
     * Si guardano tutte le versioni e non solo l'ultima, così si recuperano
     * anche i collegamenti rimasti indietro.
     *
     * @param  array<int, int>  $origini
     */
    private function relinkFromOtherVersions(InvestmentPlanVersion $version, array $origini = []): void
    {
        $vecchie = InvestmentPlanItem::query()
            ->whereHas('version', fn ($query) => $query
                ->where('grant_application_id', $version->grant_application_id)
                ->where('is_draft', false)
                ->whereKeyNot($version->id))
            ->get();

        $this->relink($vecchie, $version->items()->get(), $origini);
    }

    /**
     * Sposta i collegamenti dalle voci vecchie alle nuove corrispondenti.
     *
     * Corrisponde la voce copiata da quella riga oppure, se non si sa da dove
     * viene, l'unica con lo stesso capitolo e la stessa descrizione. Nel
     * dubbio non si sposta niente: una fattura imputata alla voce sbagliata è
     * peggio di una da ricollegare a mano, perché sembra a posto.
     *
     * @param  Collection<int, InvestmentPlanItem>  $vecchie
     * @param  Collection<int, InvestmentPlanItem>  $nuove
     * @param  array<int, int>  $origini  voce nuova => voce di origine
     */
    private function relink(Collection $vecchie, Collection $nuove, array $origini): void
    {
        $chiave = fn (InvestmentPlanItem $voce): string => $voce->grant_expense_category_id
            .'|'.mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $voce->description)));

        $nuovePerChiave = $nuove->groupBy($chiave);
        $vecchiePerChiave = $vecchie->groupBy(
            fn (InvestmentPlanItem $voce): string => $voce->investment_plan_version_id.'|'.$chiave($voce)
        );

        foreach ($vecchie as $vecchia) {
            $copie = $nuove->filter(fn (InvestmentPlanItem $voce): bool => ($origini[$voce->id] ?? null) === (int) $vecchia->id);

            if ($copie->isNotEmpty()) {
                $candidate = $copie->where('grant_expense_category_id', $vecchia->grant_expense_category_id);
            } elseif ($vecchiePerChiave[$vecchia->investment_plan_version_id.'|'.$chiave($vecchia)]->count() === 1) {
                $candidate = $nuovePerChiave->get($chiave($vecchia), collect());
            } else {
                continue;
            }

            if ($candidate->count() === 1) {
                $this->moveLinks((int) $vecchia->id, (int) $candidate->first()->id);
            }
        }
    }

    private function moveLinks(int $da, int $a): void
    {
        foreach ([Expense::class, Procurement::class, ExpenseLineAllocation::class] as $modello) {
            $modello::query()
                ->where('investment_plan_item_id', $da)
                ->update(['investment_plan_item_id' => $a]);
        }

        // Solo le richieste ancora aperte: una già decisa racconta com'era il
        // piano quel giorno.
        VariationRequest::query()
            ->where('from_investment_plan_item_id', $da)
            ->whereNotIn('status', [
                VariationRequestStatus::Approvata->value,
                VariationRequestStatus::Respinta->value,
            ])
            ->update(['from_investment_plan_item_id' => $a]);

        // La coppia titolo-voce è unica: se quella nuova c'è già non si ripete.
        $titoli = DB::table('technical_requirement_items')->where('investment_plan_item_id', $da);

        foreach ((clone $titoli)->pluck('grant_application_technical_requirement_id') as $titolo) {
            DB::table('technical_requirement_items')->insertOrIgnore([
                'grant_application_technical_requirement_id' => $titolo,
                'investment_plan_item_id' => $a,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        }

        $titoli->delete();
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
