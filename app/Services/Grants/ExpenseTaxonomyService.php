<?php

namespace App\Services\Grants;

use App\Enums\ExpenseNature;
use App\Enums\ValidationState;
use App\Models\ExpenseTaxonomyCategory;
use App\Models\ExpenseTaxonomyItem;
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\GrantExpenseCategory;
use App\Models\GrantExpenseCategoryMapping;
use App\Models\User;
use App\Support\ItalianNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Il censimento delle spese: catalogo comune e ammissibilità per bando.
 *
 * Due domande, e solo la seconda è una regola
 * -------------------------------------------
 * «Che cosa è questo bene?» è una domanda di catalogo: la risposta è la stessa
 * su ogni bando, e la dà la tassonomia. «È ammissibile?» è una domanda
 * normativa: la risposta cambia da avviso ad avviso e sta nella mappatura, con
 * la nota e l'articolo da cui viene.
 *
 * Tenerle separate è il punto di questa fase. Mescolate, la prima risposta
 * eredita l'autorevolezza della seconda: una voce «classificata» sembra anche
 * verificata ammissibile, e nessuno rilegge l'Avviso.
 *
 * Perché niente si cancella
 * -------------------------
 * Le voci già usate nelle pratiche restano valide. Una sottocategoria
 * cancellata lascerebbe righe di fattura senza classificazione su pratiche
 * già rendicontate — e il danno si vedrebbe a un controllo, non subito. Si
 * disattiva: resta leggibile dove è già in uso, non si propone più dove si
 * sceglie.
 */
class ExpenseTaxonomyService
{
    /**
     * Crea o aggiorna una categoria, riconoscendola dal codice.
     *
     * @param  array<string, mixed>  $dati
     */
    public function upsertCategory(array $dati, ?User $attore = null): ExpenseTaxonomyCategory
    {
        $codice = $this->normalizeCode($dati['code'] ?? $dati['name'] ?? '');

        if ($codice === '') {
            throw new RuntimeException('Una categoria senza codice né nome non si può registrare.');
        }

        $categoria = ExpenseTaxonomyCategory::query()->firstOrNew(['code' => $codice]);

        $categoria->fill([
            'code' => $codice,
            'name' => trim((string) ($dati['name'] ?? $codice)),
            'description' => $dati['description'] ?? $categoria->description,
            'sort_order' => (int) ($dati['sort_order'] ?? $categoria->sort_order ?? 0),
            'is_active' => (bool) ($dati['is_active'] ?? $categoria->is_active ?? true),
        ]);

        /*
         * Lo stato di validazione non si tocca aggiornando il nome.
         *
         * Se una persona ha dichiarato validata una categoria, correggerle un
         * refuso non deve rimetterla «da validare»: il lavoro di verifica
         * andrebbe rifatto per niente, e dopo la seconda volta nessuno lo rifà.
         */
        if ($categoria->validation_state === null) {
            $categoria->validation_state = ValidationState::DaValidare;
        }

        $categoria->save();

        return $categoria;
    }

    /**
     * Crea o aggiorna una sottocategoria.
     *
     * @param  array<string, mixed>  $dati
     */
    public function upsertSubcategory(
        ExpenseTaxonomyCategory $categoria,
        array $dati,
        ?User $attore = null,
    ): ExpenseTaxonomySubcategory {
        $codice = $this->normalizeCode(
            $dati['code'] ?? ($categoria->code.'-'.($dati['name'] ?? ''))
        );

        if ($codice === '') {
            throw new RuntimeException('Una sottocategoria senza codice né nome non si può registrare.');
        }

        $sotto = ExpenseTaxonomySubcategory::query()->firstOrNew(['code' => $codice]);

        $natura = $dati['nature'] ?? $sotto->nature ?? ExpenseNature::BeneFisico;

        if (is_string($natura)) {
            $natura = ExpenseNature::tryFrom($natura) ?? ExpenseNature::BeneFisico;
        }

        $sotto->fill([
            'expense_taxonomy_category_id' => $categoria->id,
            'code' => $codice,
            'name' => trim((string) ($dati['name'] ?? $codice)),
            'description' => $dati['description'] ?? $sotto->description,
            'nature' => $natura,
            'potential_technical_requirements' => $this->toList(
                $dati['potential_technical_requirements'] ?? $sotto->potential_technical_requirements
            ),
            'default_tolerance_amount' => $this->toDecimalOrNull(
                $dati['default_tolerance_amount'] ?? $sotto->default_tolerance_amount
            ),
            'default_tolerance_percent' => $this->toDecimalOrNull(
                $dati['default_tolerance_percent'] ?? $sotto->default_tolerance_percent
            ),
            'sort_order' => (int) ($dati['sort_order'] ?? $sotto->sort_order ?? 0),
            'is_active' => (bool) ($dati['is_active'] ?? $sotto->is_active ?? true),
            'notes' => $dati['notes'] ?? $sotto->notes,
        ]);

        if ($sotto->validation_state === null) {
            $sotto->validation_state = ValidationState::DaValidare;
        }

        $sotto->save();

        return $sotto;
    }

    /**
     * @param  array<string, mixed>  $dati
     */
    public function upsertItem(ExpenseTaxonomySubcategory $sotto, array $dati): ExpenseTaxonomyItem
    {
        $nome = trim((string) ($dati['name'] ?? ''));

        if ($nome === '') {
            throw new RuntimeException('Un bene o servizio tipo senza nome non si può registrare.');
        }

        $voce = ExpenseTaxonomyItem::query()->firstOrNew([
            'expense_taxonomy_subcategory_id' => $sotto->id,
            'name' => $nome,
        ]);

        $voce->fill([
            'expense_taxonomy_subcategory_id' => $sotto->id,
            'name' => $nome,
            'description' => $dati['description'] ?? $voce->description,
            'synonyms' => $this->toList($dati['synonyms'] ?? $voce->synonyms),
            'keywords' => $this->toList($dati['keywords'] ?? $voce->keywords),
            'sort_order' => (int) ($dati['sort_order'] ?? $voce->sort_order ?? 0),
            'is_active' => (bool) ($dati['is_active'] ?? $voce->is_active ?? true),
        ]);

        $voce->save();

        return $voce;
    }

    // ------------------------------------------------------------------
    // Disattivazione: niente si cancella
    // ------------------------------------------------------------------

    /**
     * Disattiva una sottocategoria, o la elimina solo se non è mai stata usata.
     *
     * @return 'deactivated'|'deleted'
     */
    public function removeSubcategory(ExpenseTaxonomySubcategory $sotto): string
    {
        $usi = $sotto->mappings()->count() + $sotto->items()->count();

        if ($usi > 0) {
            $sotto->update(['is_active' => false]);

            return 'deactivated';
        }

        $sotto->delete();

        return 'deleted';
    }

    /**
     * Unisce due sottocategorie duplicate.
     *
     * Il censimento lo compila una persona su un foglio: i duplicati sono
     * inevitabili («Scaffalature» e «Scaffalature metalliche»). L'unione
     * sposta le voci e le mappature sulla superstite e **disattiva** l'altra
     * invece di cancellarla, perché le pratiche che la citano devono
     * continuare a leggerla.
     *
     * @return array<string, int>
     */
    public function mergeSubcategories(
        ExpenseTaxonomySubcategory $superstite,
        ExpenseTaxonomySubcategory $assorbita,
    ): array {
        if ($superstite->id === $assorbita->id) {
            throw new RuntimeException('Una sottocategoria non si unisce a se stessa.');
        }

        return DB::transaction(function () use ($superstite, $assorbita): array {
            $vociSpostate = ExpenseTaxonomyItem::query()
                ->where('expense_taxonomy_subcategory_id', $assorbita->id)
                ->update(['expense_taxonomy_subcategory_id' => $superstite->id]);

            $mappatureSpostate = 0;
            $mappatureScartate = 0;

            foreach ($assorbita->mappings()->get() as $mappatura) {
                /*
                 * Una mappatura che esiste già sulla superstite non si
                 * sovrascrive: due righe sullo stesso capitolo darebbero
                 * un'ammissibilità che dipende dall'ordine di lettura.
                 * Quella in conflitto si scarta e si conta, così l'operatore
                 * sa che c'era qualcosa da guardare.
                 */
                $esiste = GrantExpenseCategoryMapping::query()
                    ->where('grant_expense_category_id', $mappatura->grant_expense_category_id)
                    ->where('expense_taxonomy_category_id', $mappatura->expense_taxonomy_category_id)
                    ->where('expense_taxonomy_subcategory_id', $superstite->id)
                    ->exists();

                if ($esiste) {
                    $mappatureScartate++;

                    continue;
                }

                $mappatura->update(['expense_taxonomy_subcategory_id' => $superstite->id]);
                $mappatureSpostate++;
            }

            $assorbita->update([
                'is_active' => false,
                'notes' => trim(
                    (string) $assorbita->notes
                    .sprintf("\nUnita a «%s» (#%d).", $superstite->name, $superstite->id)
                ),
            ]);

            return [
                'items_moved' => (int) $vociSpostate,
                'mappings_moved' => $mappatureSpostate,
                'mappings_skipped' => $mappatureScartate,
            ];
        });
    }

    // ------------------------------------------------------------------
    // Ammissibilità per bando
    // ------------------------------------------------------------------

    /**
     * Registra l'ammissibilità di una voce su un capitolo di un bando.
     *
     * @param  array<string, mixed>  $dati
     */
    public function setEligibility(
        GrantExpenseCategory $capitolo,
        ExpenseTaxonomyCategory $categoria,
        ?ExpenseTaxonomySubcategory $sotto,
        array $dati,
    ): GrantExpenseCategoryMapping {
        if ($sotto !== null && (int) $sotto->expense_taxonomy_category_id !== (int) $categoria->id) {
            /*
             * La sottocategoria deve appartenere alla categoria indicata.
             *
             * Senza il controllo si potrebbe dichiarare ammissibile
             * «Scaffalature» sotto «Software»: la riga esisterebbe, la
             * ricerca la troverebbe, e l'ammissibilità risulterebbe decisa su
             * una coppia che non esiste.
             */
            throw new RuntimeException(sprintf(
                'La sottocategoria «%s» non appartiene alla categoria «%s».',
                $sotto->name,
                $categoria->name
            ));
        }

        $mappatura = GrantExpenseCategoryMapping::query()->firstOrNew([
            'grant_expense_category_id' => $capitolo->id,
            'expense_taxonomy_category_id' => $categoria->id,
            'expense_taxonomy_subcategory_id' => $sotto?->id,
        ]);

        $mappatura->fill([
            'grant_expense_category_id' => $capitolo->id,
            'expense_taxonomy_category_id' => $categoria->id,
            'expense_taxonomy_subcategory_id' => $sotto?->id,
            'is_eligible' => (bool) ($dati['is_eligible'] ?? true),
            'eligibility_note' => $dati['eligibility_note'] ?? $mappatura->eligibility_note,
            'source_reference' => $dati['source_reference'] ?? $mappatura->source_reference,
        ]);

        if ($mappatura->validation_state === null) {
            $mappatura->validation_state = ValidationState::DaValidare;
        }

        $mappatura->save();

        return $mappatura;
    }

    /**
     * Una sottocategoria è ammissibile su un bando? E su quale capitolo?
     *
     * Tre esiti, e il terzo è il più importante:
     *
     * - `eligible` → c'è una riga che lo dice, con capitolo e fonte;
     * - `not_eligible` → c'è una riga che lo nega;
     * - **`unknown`** → nessuno l'ha ancora deciso. Non è un «sì» e non è un
     *   «no»: è la risposta che manda a leggere l'Avviso, ed è l'unica onesta
     *   su un censimento in corso. Restituire «ammissibile» per assenza di
     *   divieto farebbe passare spese che il bando non copre.
     *
     * @return array<string, mixed>
     */
    public function eligibility(
        int $grantProgramId,
        ExpenseTaxonomySubcategory $sotto,
    ): array {
        /** @var Collection<int, GrantExpenseCategoryMapping> $righe */
        $righe = GrantExpenseCategoryMapping::query()
            ->whereHas('grantCategory', fn ($q) => $q->where('grant_program_id', $grantProgramId))
            ->where('expense_taxonomy_category_id', $sotto->expense_taxonomy_category_id)
            ->where(function ($q) use ($sotto): void {
                $q->where('expense_taxonomy_subcategory_id', $sotto->id)
                    ->orWhereNull('expense_taxonomy_subcategory_id');
            })
            ->with(['grantCategory', 'taxonomySubcategory'])
            ->get();

        if ($righe->isEmpty()) {
            return [
                'status' => 'unknown',
                'message' => sprintf(
                    'Per «%s» su questo bando l\'ammissibilità non è ancora stata registrata: '
                    .'va letta nell\'Avviso. «Non registrata» non vuol dire «ammissibile».',
                    $sotto->name
                ),
                'category' => null,
                'source_reference' => null,
                'validation_state' => null,
            ];
        }

        /*
         * La riga specifica vince su quella generica.
         *
         * È il caso «la categoria sì, ma questa voce no», che è quello che fa
         * cadere le domande: se vincesse la generica, la voce esclusa
         * risulterebbe ammissibile.
         */
        $scelta = $righe->sortByDesc(fn (GrantExpenseCategoryMapping $m): int => $m->isSpecific() ? 1 : 0)
            ->first();

        return [
            'status' => $scelta->is_eligible ? 'eligible' : 'not_eligible',
            'message' => $scelta->is_eligible
                ? sprintf('Ammissibile sul capitolo «%s».', (string) $scelta->grantCategory?->label())
                : sprintf(
                    'NON ammissibile su questo bando%s.',
                    filled($scelta->eligibility_note) ? ': '.$scelta->eligibility_note : ''
                ),
            'category' => $scelta->grantCategory?->label(),
            'grant_expense_category_id' => $scelta->grant_expense_category_id,
            'specific' => $scelta->isSpecific(),
            'note' => $scelta->eligibility_note,
            'source_reference' => $scelta->source_reference,
            'validation_state' => $scelta->validation_state?->value,
        ];
    }

    // ------------------------------------------------------------------
    // Ricerca e classificazione per parole chiave
    // ------------------------------------------------------------------

    /**
     * Cerca nella tassonomia, per nome, sinonimo o parola chiave.
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(string $testo, int $limite = 20): array
    {
        $testo = trim($testo);

        if ($testo === '') {
            return [];
        }

        $like = '%'.str_replace('%', '\%', Str::lower($testo)).'%';

        $sottocategorie = ExpenseTaxonomySubcategory::query()
            ->active()
            ->with('category')
            ->where(function ($q) use ($like): void {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(code) LIKE ?', [$like]);
            })
            ->limit($limite)
            ->get();

        $risultati = [];

        foreach ($sottocategorie as $sotto) {
            $risultati[$sotto->id] = $this->describeSubcategory($sotto, 'nome');
        }

        /*
         * Le voci del terzo livello portano con sé la loro sottocategoria.
         *
         * Chi cerca «plotter» non vuole sapere che si chiama «Hardware di
         * stampa»: vuole la riga su cui classificare.
         */
        $voci = ExpenseTaxonomyItem::query()
            ->active()
            ->with('subcategory.category')
            ->limit(200)
            ->get()
            ->filter(fn (ExpenseTaxonomyItem $voce): bool => $voce->matches($testo));

        foreach ($voci as $voce) {
            $sotto = $voce->subcategory;

            if ($sotto === null || ! $sotto->is_active) {
                continue;
            }

            if (isset($risultati[$sotto->id])) {
                $risultati[$sotto->id]['matched_items'][] = $voce->name;

                continue;
            }

            $descrizione = $this->describeSubcategory($sotto, 'bene o servizio');
            $descrizione['matched_items'] = [$voce->name];

            $risultati[$sotto->id] = $descrizione;
        }

        return array_slice(array_values($risultati), 0, $limite);
    }

    /**
     * @return array<string, mixed>
     */
    private function describeSubcategory(ExpenseTaxonomySubcategory $sotto, string $via): array
    {
        return [
            'subcategory_id' => $sotto->id,
            'code' => $sotto->code,
            'name' => $sotto->name,
            'category' => $sotto->category?->name,
            'category_id' => $sotto->expense_taxonomy_category_id,
            'nature' => $sotto->nature->value,
            'nature_label' => $sotto->nature->label(),
            'matched_by' => $via,
            'matched_items' => [],
            'requires_delivery_proof' => $sotto->nature->requiresDeliveryProof(),
            'potential_technical_requirements' => $sotto->potentialTechnicalRequirements(),
            'validation_state' => $sotto->validation_state?->value,
        ];
    }

    // ------------------------------------------------------------------
    // Lettura per l'interfaccia
    // ------------------------------------------------------------------

    /**
     * L'albero completo, con i conteggi d'uso.
     *
     * @return array<int, array<string, mixed>>
     */
    public function tree(bool $soloAttive = false): array
    {
        $categorie = ExpenseTaxonomyCategory::query()
            ->when($soloAttive, fn ($q) => $q->where('is_active', true))
            ->with(['subcategories' => function ($q) use ($soloAttive): void {
                $q->when($soloAttive, fn ($qq) => $qq->where('is_active', true))
                    ->withCount(['items', 'mappings']);
            }])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return $categorie->map(fn (ExpenseTaxonomyCategory $categoria): array => [
            'id' => $categoria->id,
            'code' => $categoria->code,
            'name' => $categoria->name,
            'description' => $categoria->description,
            'is_active' => $categoria->is_active,
            'validation_state' => $categoria->validation_state?->value,
            'subcategories' => $categoria->subcategories->map(
                fn (ExpenseTaxonomySubcategory $sotto): array => [
                    'id' => $sotto->id,
                    'code' => $sotto->code,
                    'name' => $sotto->name,
                    'nature' => $sotto->nature->value,
                    'nature_label' => $sotto->nature->label(),
                    'requires_delivery_proof' => $sotto->nature->requiresDeliveryProof(),
                    'potential_technical_requirements' => $sotto->potentialTechnicalRequirements(),
                    'default_tolerance_amount' => $sotto->default_tolerance_amount,
                    'default_tolerance_percent' => $sotto->default_tolerance_percent,
                    'has_tolerance' => $sotto->hasTolerance(),
                    'items_count' => (int) ($sotto->items_count ?? 0),
                    'mappings_count' => (int) ($sotto->mappings_count ?? 0),
                    'is_active' => $sotto->is_active,
                    'validation_state' => $sotto->validation_state?->value,
                    'notes' => $sotto->notes,
                ]
            )->values()->all(),
        ])->values()->all();
    }

    // ------------------------------------------------------------------
    // Normalizzazione
    // ------------------------------------------------------------------

    /**
     * Il codice: minuscolo, senza accenti, con i trattini.
     *
     * Serve perché il censimento arriva da un foglio Excel compilato a mano:
     * «Macchinari e attrezzature», «macchinari-attrezzature» e «Macchinari  e
     * Attrezzature» devono finire sulla stessa riga, altrimenti il primo
     * import crea tre categorie identiche.
     */
    public function normalizeCode(string $valore): string
    {
        $valore = trim($valore);

        if ($valore === '') {
            return '';
        }

        return Str::limit(Str::slug($valore), 40, '');
    }

    /**
     * @param  mixed  $valore
     * @return array<int, string>|null
     */
    private function toList($valore): ?array
    {
        if ($valore === null || $valore === '') {
            return null;
        }

        if (is_string($valore)) {
            /*
             * Il separatore è il PUNTO E VIRGOLA, non la virgola.
             *
             * «SCIA (possibile, da valutare sull'intervento)» è *un* titolo
             * che contiene una virgola: separando anche su quella diventava
             * due titoli — «SCIA (possibile» e «da valutare sull'intervento)»
             * — e la pratica si ritrovava un requisito tecnico con un nome
             * tronco che nessuno avrebbe capito da dove venisse.
             *
             * La virgola dentro un titolo o un sinonimo è normale; il punto e
             * virgola no, ed è quello che le istruzioni del foglio chiedono.
             */
            $pezzi = preg_split('/[;\n]+/', $valore) ?: [];
        } elseif (is_array($valore)) {
            $pezzi = $valore;
        } else {
            return null;
        }

        $lista = [];

        foreach ($pezzi as $pezzo) {
            $pezzo = trim((string) $pezzo);

            if ($pezzo !== '') {
                $lista[$pezzo] = $pezzo;
            }
        }

        return $lista === [] ? null : array_values($lista);
    }

    /**
     * @param  mixed  $valore
     */
    private function toDecimalOrNull($valore): ?float
    {
        // Il «%» di una percentuale non è compito di ItalianNumber: via prima.
        if (is_string($valore)) {
            $valore = str_replace('%', '', $valore);
        }

        // La stessa lettura all'italiana di ogni altro importo: «1.800» è
        // milleottocento, «1250.50» è milleduecentocinquanta e cinquanta. Un
        // valore già in forma canonica resta tale, così quando il controller ha
        // già normalizzato in «1800.25» questo secondo passaggio non lo rovina
        // (prima «1800.25» diventava 180025).
        $canonico = ItalianNumber::toDecimalString($valore);

        return is_numeric($canonico) ? (float) $canonico : null;
    }
}
