<?php

namespace Database\Seeders;

use App\Enums\ExpenseNature;
use App\Models\ExpenseTaxonomyCategory;
use App\Models\ExpenseTaxonomySubcategory;
use App\Services\Grants\ExpenseTaxonomyService;
use Illuminate\Database\Seeder;

/**
 * Struttura della tassonomia delle spese, e poche voci d'esempio.
 *
 * ATTENZIONE: **il censimento vero lo compila la consulente.** Qui c'è solo la
 * struttura con gli esempi citati nel brief, tutti `da_validare`.
 *
 * Perché pochi esempi e non un catalogo plausibile
 * ------------------------------------------------
 * Un catalogo di duecento voci «ragionevoli» generate da qui sembrerebbe un
 * censimento fatto. Nessuno riaprirebbe il foglio, e le voci inventate
 * entrerebbero nelle pratiche con l'aria di dati verificati — che è il modo
 * più rapido per classificare spese su sottocategorie che nessuno ha mai
 * confermato.
 *
 * Idempotente: si riconosce dal codice. Rieseguirlo non duplica e **non
 * sovrascrive** le tolleranze né gli stati di validazione già impostati.
 */
class ExpenseTaxonomySeeder extends Seeder
{
    public function run(): void
    {
        $taxonomy = app(ExpenseTaxonomyService::class);

        foreach ($this->struttura() as $ordine => $datiCategoria) {
            $categoria = $taxonomy->upsertCategory([
                'code' => $datiCategoria['code'],
                'name' => $datiCategoria['name'],
                'description' => $datiCategoria['description'] ?? null,
                'sort_order' => $ordine,
            ]);

            foreach ($datiCategoria['subcategories'] ?? [] as $ordineSotto => $datiSotto) {
                $sotto = $this->sottocategoriaEsistente($categoria, $datiSotto['code']);

                $taxonomy->upsertSubcategory($categoria, [
                    'code' => $datiSotto['code'],
                    'name' => $datiSotto['name'],
                    'nature' => $datiSotto['nature']->value,
                    'potential_technical_requirements' => $datiSotto['titles'] ?? null,
                    'sort_order' => $ordineSotto,

                    /*
                     * Le tolleranze NON si impostano qui.
                     *
                     * «Entro 100 euro è irrilevante» è l'esempio citato nella
                     * riunione, non una norma: scriverlo nel seeder lo
                     * trasformerebbe in una soglia attiva su tutte le pratiche
                     * senza che nessuno l'abbia decisa, e gli scostamenti
                     * sotto soglia passerebbero in silenzio.
                     *
                     * Null = ogni scostamento è rilevante, che è il verso
                     * prudente finché la soglia non è una decisione.
                     */
                    'default_tolerance_amount' => $sotto?->default_tolerance_amount,
                    'default_tolerance_percent' => $sotto?->default_tolerance_percent,

                    'notes' => $datiSotto['notes'] ?? $sotto?->notes,
                ]);
            }
        }
    }

    private function sottocategoriaEsistente(
        ExpenseTaxonomyCategory $categoria,
        string $codice,
    ): ?ExpenseTaxonomySubcategory {
        return $categoria->subcategories()
            ->where('code', app(ExpenseTaxonomyService::class)->normalizeCode($codice))
            ->first();
    }

    /**
     * Le categorie citate nel brief, con una o due sottocategorie d'esempio.
     *
     * @return array<int, array<string, mixed>>
     */
    private function struttura(): array
    {
        return [
            [
                'code' => 'macchinari-attrezzature',
                'name' => 'Macchinari e attrezzature',
                'description' => 'DA VALIDARE: struttura d\'esempio, il censimento lo compila la consulente.',
                'subcategories' => [
                    [
                        'code' => 'scaffalature',
                        'name' => 'Scaffalature',
                        'nature' => ExpenseNature::BeneFisico,
                        'notes' => 'Esempio dalla riunione del 26/11/2026 (caso della variazione).',
                    ],
                ],
            ],
            [
                'code' => 'opere-murarie',
                'name' => 'Opere murarie e assimilate',
                'description' => 'DA VALIDARE: molti bandi limitano il peso di questa categoria sul totale.',
                'subcategories' => [
                    [
                        'code' => 'vetrate-divisorie',
                        'name' => 'Vetrate divisorie',
                        'nature' => ExpenseNature::Opera,

                        /*
                         * «Possibile SCIA», non «SCIA».
                         *
                         * Il titolo dipende dall'intervento: le stesse vetrate
                         * possono stare in edilizia libera. Qui si registra la
                         * possibilità, che diventa un suggerimento da
                         * confermare, e non un requisito aperto da sé.
                         */
                        'titles' => ['SCIA (possibile, da valutare sull\'intervento)'],
                        'notes' => 'Esempio dalla riunione: destinazione del risparmio sulle scaffalature.',
                    ],
                    [
                        'code' => 'tettoie',
                        'name' => 'Tettoie',
                        'nature' => ExpenseNature::Opera,
                        'titles' => ['SCIA (possibile, da valutare sull\'intervento)'],
                    ],
                ],
            ],
            [
                'code' => 'arredi',
                'name' => 'Arredi',
                'subcategories' => [
                    [
                        'code' => 'arredi-generici',
                        'name' => 'Arredi generici',
                        'nature' => ExpenseNature::BeneFisico,
                    ],
                ],
            ],
            [
                'code' => 'hardware',
                'name' => 'Hardware',
                'subcategories' => [
                    [
                        'code' => 'computer',
                        'name' => 'Computer',
                        'nature' => ExpenseNature::BeneFisico,
                    ],
                    [
                        'code' => 'periferiche-stampa',
                        'name' => 'Periferiche di stampa',
                        'nature' => ExpenseNature::BeneFisico,
                        'notes' => 'Esempio dalla riunione: plotter su fattura multipla.',
                    ],
                    [
                        'code' => 'fotocamere',
                        'name' => 'Fotocamere e attrezzature foto-video',
                        'nature' => ExpenseNature::BeneFisico,
                    ],
                ],
            ],
            [
                'code' => 'software',
                'name' => 'Software',
                'subcategories' => [
                    [
                        'code' => 'licenze-software',
                        'name' => 'Licenze software',

                        // Natura «software»: il ciclo documentale non chiede
                        // il DDT, perche' non c'e' nessuna consegna da provare.
                        'nature' => ExpenseNature::Software,
                    ],
                ],
            ],
            [
                'code' => 'consulenze',
                'name' => 'Consulenze',
                'subcategories' => [
                    [
                        'code' => 'consulenze-specialistiche',
                        'name' => 'Consulenze specialistiche',
                        'nature' => ExpenseNature::Servizio,
                    ],
                ],
            ],
            [
                'code' => 'comunicazione-marketing',
                'name' => 'Comunicazione e marketing',
                'subcategories' => [
                    [
                        'code' => 'comunicazione-generica',
                        'name' => 'Attività di comunicazione',
                        'nature' => ExpenseNature::Servizio,
                    ],
                ],
            ],
            [
                'code' => 'leasing',
                'name' => 'Leasing',
                'description' => 'DA VALIDARE: quali canoni siano rendicontabili dipende dal bando.',
                'subcategories' => [
                    [
                        'code' => 'leasing-strumentale',
                        'name' => 'Leasing strumentale',
                        'nature' => ExpenseNature::Leasing,
                        'notes' => 'Il piano canoni deve risultare dal contratto. '
                            .'Quali canoni siano ammissibili: DA VALIDARE per bando.',
                    ],
                ],
            ],
        ];
    }
}
