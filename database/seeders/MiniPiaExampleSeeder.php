<?php

namespace Database\Seeders;

use App\Enums\AidForm;
use App\Enums\AidScheme;
use App\Enums\CompanySizeClass;
use App\Enums\GrantPhase;
use App\Enums\GrantProgramStatus;
use App\Enums\GrantRuleType;
use App\Enums\RuleSeverity;
use App\Enums\ValidationState;
use App\Models\DocumentType;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use Illuminate\Database\Seeder;

/*
|--------------------------------------------------------------------------
| DA VALIDARE CON SERENA — TUTTO IL CONTENUTO DI QUESTO FILE
|--------------------------------------------------------------------------
|
| Questo seeder serve a far vedere come si configura un bando: la struttura
| dei capitoli di spesa, delle intensità e delle regole parametriche.
|
| NESSUNO dei numeri qui sotto è stato verificato su fonte normativa:
| - le percentuali di intensità,
| - i massimali,
| - la soglia «innovazione + marketing >= 10% dell'investimento totale»,
| - l'elenco dei documenti per fase.
|
| Per questo ogni riga nasce con validation_state = da_validare e
| l'interfaccia mostra l'avviso «Regola da validare» accanto a ciascuna.
| Non usare questi valori su una pratica reale prima della validazione.
|
*/
class MiniPiaExampleSeeder extends Seeder
{
    private const SLUG = 'minipia-esempio';

    public function run(): void
    {
        $program = $this->program();

        $this->categories($program);
        $this->intensities($program);
        $this->rules($program);
        $this->documentRequirements($program);
    }

    private function program(): GrantProgram
    {
        /** @var GrantProgram $program */
        $program = GrantProgram::query()->updateOrCreate(
            ['slug' => self::SLUG],
            [
                'name' => 'MiniPIA (struttura di esempio)',
                'funding_entity' => 'Regione Puglia',
                'measure' => 'PIA Piccole Imprese — struttura dimostrativa',
                'territory' => 'Puglia',
                'description' => 'Esempio di configurazione del catalogo. I valori NON sono '
                    .'verificati su fonte normativa e vanno validati prima dell\'uso.',
                'aid_scheme' => AidScheme::Exemption,
                'aid_forms' => [AidForm::Grant->value, AidForm::SubsidizedLoan->value],
                'cumulation_notes' => 'DA VALIDARE: verificare la cumulabilità con altri aiuti '
                    .'sugli stessi costi e il rispetto dell\'intensità massima complessiva.',
                /*
                 * Il vincolo: tre anni dalla fine dell'investimento.
                 *
                 * VALIDATO il 26/11/2026 (Avviso MiniPIA art. 16). Serve a
                 * confrontarlo con la scadenza del titolo di disponibilità
                 * della sede: una locazione che finisce prima è valida alla
                 * domanda e insufficiente per la misura.
                 */
                'retention_months' => 36,

                'status' => GrantProgramStatus::Open,
                'eligible_company_sizes' => [
                    CompanySizeClass::Micro->value,
                    CompanySizeClass::Piccola->value,
                    CompanySizeClass::Media->value,
                ],
                'need_categories' => ['macchinari', 'digitalizzazione', 'innovazione', 'internazionalizzazione'],
                'notes' => 'Seeder dimostrativo: sostituire con i dati reali del bando.',
                'validation_state' => ValidationState::DaValidare,
                'is_active' => true,
            ]
        );

        return $program;
    }

    private function categories(GrantProgram $program): void
    {
        $categories = [
            [
                'code' => 'PROD',
                'name' => 'Attivi materiali e investimento produttivo',
                'description' => 'Macchinari, impianti, attrezzature, opere murarie.',
                'counts_toward_threshold' => false,
                'threshold_group' => null,
            ],
            [
                'code' => 'INN',
                'name' => 'Innovazione tecnologica',
                'description' => 'Ricerca industriale, sviluppo sperimentale, innovazione di processo.',
                // DA VALIDARE: concorre alla soglia minima assieme a MKT.
                'counts_toward_threshold' => true,
                'threshold_group' => 'innovazione_marketing',
            ],
            [
                'code' => 'MKT',
                'name' => 'Comunicazione e marketing',
                'description' => 'Internazionalizzazione, promozione, comunicazione digitale.',
                'counts_toward_threshold' => true,
                'threshold_group' => 'innovazione_marketing',
            ],
            [
                'code' => 'CONS',
                'name' => 'Servizi di consulenza',
                'description' => 'Consulenze specialistiche ammissibili.',
                'counts_toward_threshold' => false,
                'threshold_group' => null,
            ],
        ];

        foreach ($categories as $sortOrder => $category) {
            $program->expenseCategories()->updateOrCreate(
                ['code' => $category['code']],
                $category + [
                    'sort_order' => $sortOrder,
                    'is_active' => true,
                    // DA VALIDARE CON SERENA: nessuna quota per capitolo è
                    // stata verificata, quindi non ne viene inventata nessuna.
                    'min_share_percent' => null,
                    'max_share_percent' => null,
                    'max_amount' => null,
                    'validation_state' => ValidationState::DaValidare->value,
                ]
            );
        }
    }

    /**
     * Intensità di aiuto per dimensione d'impresa.
     *
     * DA VALIDARE CON SERENA: le percentuali sono segnaposto. Sono qui per
     * mostrare che l'intensità si configura per dimensione e per capitolo,
     * non per indicare valori corretti.
     */
    private function intensities(GrantProgram $program): void
    {
        $categoryIds = $program->expenseCategories()->pluck('id', 'code')->all();

        $rows = [
            ['code' => 'PROD', 'size' => CompanySizeClass::Micro, 'percentage' => 45.0],
            ['code' => 'PROD', 'size' => CompanySizeClass::Piccola, 'percentage' => 45.0],
            ['code' => 'PROD', 'size' => CompanySizeClass::Media, 'percentage' => 35.0],
            ['code' => 'INN', 'size' => null, 'percentage' => 50.0],
            ['code' => 'MKT', 'size' => null, 'percentage' => 50.0],
            ['code' => 'CONS', 'size' => null, 'percentage' => 50.0],
        ];

        foreach ($rows as $row) {
            $categoryId = $categoryIds[$row['code']] ?? null;

            if ($categoryId === null) {
                continue;
            }

            $program->aidIntensities()->updateOrCreate(
                [
                    'grant_expense_category_id' => $categoryId,
                    'company_size' => $row['size']?->value,
                ],
                [
                    'percentage' => $row['percentage'],
                    'max_amount' => null,
                    'notes' => 'DA VALIDARE: percentuale di esempio, non verificata su fonte normativa.',
                    'validation_state' => ValidationState::DaValidare->value,
                ]
            );
        }
    }

    /**
     * La regola citata dal committente, configurata come dato.
     *
     * Non c'è nessun `if` nel codice che conosca il 10%: la percentuale è nel
     * campo `params`, l'ambito in `scope`. Cambiarla è una modifica da
     * interfaccia, non un rilascio.
     */
    private function rules(GrantProgram $program): void
    {
        $rules = [
            [
                'type' => GrantRuleType::MinShare,
                'scope' => ['threshold_group' => 'innovazione_marketing'],
                'params' => ['percent' => 10],
                'message' => 'Innovazione tecnologica e comunicazione/marketing devono pesare '
                    .'almeno il 10% dell\'investimento totale.',
                'severity' => RuleSeverity::Blocking,
                'sort_order' => 0,
            ],
            [
                'type' => GrantRuleType::Deadline,
                'scope' => null,
                'params' => ['months' => 18, 'event' => 'granted_at'],
                'message' => 'L\'investimento va concluso entro 18 mesi dalla concessione.',
                'severity' => RuleSeverity::Warning,
                'sort_order' => 1,
            ],
            [
                'type' => GrantRuleType::DocumentValidity,
                'scope' => ['document_type_codes' => ['visura_camerale']],
                'params' => ['days' => 180],
                'message' => 'La visura camerale non deve essere anteriore a 180 giorni.',
                'severity' => RuleSeverity::Warning,
                'sort_order' => 2,
            ],
        ];

        foreach ($rules as $rule) {
            $program->rules()->updateOrCreate(
                [
                    'type' => $rule['type']->value,
                    'sort_order' => $rule['sort_order'],
                ],
                [
                    'scope' => $rule['scope'],
                    'params' => $rule['params'],
                    'message' => $rule['message'],
                    'severity' => $rule['severity']->value,
                    'is_active' => true,
                    // DA VALIDARE CON SERENA: la soglia del 10%, i 18 mesi e i
                    // 180 giorni non sono stati verificati.
                    'validation_state' => ValidationState::DaValidare->value,
                ]
            );
        }
    }

    /**
     * DA VALIDARE CON SERENA: l'abbinamento documento/fase è plausibile ma non
     * verificato sul bando reale.
     */
    private function documentRequirements(GrantProgram $program): void
    {
        $typeIds = DocumentType::query()->pluck('id', 'code')->all();

        $requirements = [
            ['visura_camerale', GrantPhase::Application, true, GrantDocumentRequirement::SCOPE_BASE,
                'Serve la visura camerale aggiornata. Possiamo richiederla noi se preferite.'],
            ['bilancio', GrantPhase::Application, true, GrantDocumentRequirement::SCOPE_BASE,
                'Gli ultimi due bilanci depositati, in PDF.'],
            ['dichiarazione_dimensione_impresa', GrantPhase::Application, true, GrantDocumentRequirement::SCOPE_BASE,
                'Dichiarazione della dimensione aziendale: vi inviamo noi il modulo da firmare.'],
            ['documento_identita_legale_rappresentante', GrantPhase::Application, true, GrantDocumentRequirement::SCOPE_BASE,
                'Carta d\'identità o passaporto del legale rappresentante, fronte e retro, in corso di validità.'],
            ['preventivo', GrantPhase::Application, true, GrantDocumentRequirement::SCOPE_SPECIFIC,
                'I preventivi dei fornitori per ogni acquisto previsto. Devono riportare la descrizione del bene e l\'importo senza IVA.'],
            ['dichiarazione_de_minimis', GrantPhase::Application, false, GrantDocumentRequirement::SCOPE_SPECIFIC,
                'Dichiarazione degli altri contributi pubblici ricevuti negli ultimi anni.'],
            ['durc', GrantPhase::InterimReport, true, GrantDocumentRequirement::SCOPE_BASE,
                'Il DURC lo verifichiamo noi: vi avvisiamo solo se risulta irregolare.'],
            ['fattura', GrantPhase::InterimReport, true, GrantDocumentRequirement::SCOPE_SPECIFIC,
                'Le fatture degli acquisti già effettuati. Il formato XML o P7M va benissimo: è quello che vi manda il fornitore.'],
            ['quietanza', GrantPhase::InterimReport, true, GrantDocumentRequirement::SCOPE_SPECIFIC,
                'La prova del pagamento di ogni fattura: ricevuta del bonifico o estratto conto.'],
            ['fattura', GrantPhase::FinalReport, true, GrantDocumentRequirement::SCOPE_SPECIFIC,
                'Le fatture rimanenti, per chiudere la rendicontazione.'],
            ['quietanza', GrantPhase::FinalReport, true, GrantDocumentRequirement::SCOPE_SPECIFIC,
                'Le quietanze dei pagamenti rimanenti.'],
        ];

        foreach ($requirements as $sortOrder => [$code, $phase, $mandatory, $scope, $instructions]) {
            $typeId = $typeIds[$code] ?? null;

            if ($typeId === null) {
                continue;
            }

            $program->documentRequirements()->updateOrCreate(
                [
                    'document_type_id' => $typeId,
                    'phase' => $phase->value,
                ],
                [
                    'is_mandatory' => $mandatory,
                    'scope' => $scope,
                    'client_instructions' => $instructions,
                    'sort_order' => $sortOrder,
                    'is_active' => true,
                ]
            );
        }
    }
}
