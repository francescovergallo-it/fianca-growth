<?php

namespace Database\Seeders;

use App\Models\DocumentType;
use Illuminate\Database\Seeder;

/**
 * Catalogo dei tipi di documento.
 *
 * Idempotente: si riconosce dal `code`, quindi rieseguirlo non duplica nulla
 * e non sovrascrive le personalizzazioni fatte dall'operatore sui giorni di
 * validità — aggiorna solo nome e descrizione.
 *
 * ATTENZIONE: i giorni di validità sono VALORI DI PARTENZA NON VERIFICATI.
 */
class DocumentTypeSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->types() as $sortOrder => $type) {
            $existing = DocumentType::query()->where('code', $type['code'])->first();

            if ($existing !== null) {
                // Non toccare default_validity_days: se Serena l'ha corretto,
                // il seeder non deve riportarlo al valore di esempio.
                $existing->update([
                    'name' => $type['name'],
                    'description' => $type['description'],
                    'is_base_document' => $type['is_base_document'],
                    'requires_year' => $type['requires_year'],
                    'sort_order' => $sortOrder,
                ]);

                continue;
            }

            DocumentType::query()->create($type + ['sort_order' => $sortOrder]);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function types(): array
    {
        return [
            [
                'code' => 'visura_camerale',
                'name' => 'Visura camerale',
                'description' => 'Visura ordinaria della Camera di Commercio.',
                // DA VALIDARE CON SERENA: molti bandi chiedono la visura con
                // data non anteriore a 6 mesi, altri a 90 giorni.
                'default_validity_days' => 180,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                'code' => 'durc',
                'name' => 'DURC',
                'description' => 'Documento Unico di Regolarità Contributiva.',
                // DA VALIDARE CON SERENA.
                'default_validity_days' => 120,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                'code' => 'bilancio',
                'name' => 'Bilancio d\'esercizio',
                'description' => 'Bilancio depositato, con nota integrativa se presente.',
                'default_validity_days' => null,
                'is_base_document' => true,
                'requires_year' => true,
            ],
            [
                'code' => 'dichiarazione_redditi',
                'name' => 'Dichiarazione dei redditi',
                'description' => 'Modello Redditi o Unico dell\'anno di riferimento.',
                'default_validity_days' => null,
                'is_base_document' => true,
                'requires_year' => true,
            ],
            [
                'code' => 'documento_identita_legale_rappresentante',
                'name' => 'Documento d\'identità del legale rappresentante',
                'description' => 'Carta d\'identità o passaporto in corso di validità.',
                'default_validity_days' => null,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                'code' => 'statuto',
                'name' => 'Statuto',
                'description' => 'Statuto vigente della società.',
                'default_validity_days' => null,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                'code' => 'atto_costitutivo',
                'name' => 'Atto costitutivo',
                'description' => null,
                'default_validity_days' => null,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                'code' => 'dichiarazione_dimensione_impresa',
                'name' => 'Dichiarazione di dimensione d\'impresa',
                'description' => 'Autocertificazione della dimensione, con imprese associate e collegate.',
                'default_validity_days' => null,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                /*
                 * Centrale dei Rischi (Banca d'Italia).
                 *
                 * Serve a validare il DSCR: i finanziamenti in essere
                 * dichiarati dall'azienda e quelli che risultano alla Banca
                 * d'Italia non sempre coincidono, e la differenza cambia il
                 * denominatore del rapporto.
                 *
                 * Validita' NON impostata: la segnalazione e' mensile ma
                 * quanto si possa considerare attuale e' una valutazione di
                 * merito. [DA VALIDARE con Serena]
                 */
                'code' => 'centrale_rischi',
                'name' => 'Centrale dei Rischi (Banca d\'Italia)',
                'description' => 'Segnalazione delle esposizioni verso il sistema bancario. '
                    .'Serve a verificare i finanziamenti in essere dichiarati.',
                'default_validity_days' => null,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                /*
                 * Titolo di disponibilita' della sede.
                 *
                 * Obbligatorio in quasi ogni misura che finanzi un
                 * investimento immobiliare o impiantistico: senza, non si
                 * dimostra di poter intervenire sull'immobile.
                 */
                'code' => 'titolo_disponibilita_sede',
                'name' => 'Titolo di disponibilità della sede',
                'description' => 'Contratto di locazione, atto di compravendita o comodato, '
                    .'con la durata. Idealmente accompagnato dalla planimetria dei locali.',
                'default_validity_days' => null,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                'code' => 'dichiarazione_de_minimis',
                'name' => 'Dichiarazione de minimis',
                'description' => 'Autocertificazione degli aiuti in de minimis ricevuti.',
                'default_validity_days' => null,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'preventivo',
                'name' => 'Preventivo',
                'description' => 'Preventivo del fornitore per una voce del piano investimenti.',
                'default_validity_days' => null,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'fattura',
                'name' => 'Fattura',
                'description' => 'Fattura di acquisto (XML, P7M o PDF).',
                'default_validity_days' => null,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'quietanza',
                'name' => 'Quietanza di pagamento',
                'description' => 'Ricevuta del bonifico o estratto conto con evidenza del pagamento.',
                'default_validity_days' => null,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'domanda_presentata',
                'name' => 'Domanda presentata',
                'description' => 'Copia della domanda inviata all\'ente: è la fonte del piano investimenti.',
                'default_validity_days' => null,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'provvedimento_concessione',
                'name' => 'Provvedimento di concessione',
                'description' => 'Atto con cui l\'ente concede l\'agevolazione.',
                'default_validity_days' => null,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'altro',
                'name' => 'Altro documento',
                'description' => 'Da usare quando il tipo non è in elenco. Meglio aggiungere un tipo nuovo.',
                'default_validity_days' => null,
                'is_base_document' => false,
                'requires_year' => false,
            ],
        ];
    }
}
