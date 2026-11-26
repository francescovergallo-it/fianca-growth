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
                $aggiornamento = [
                    'name' => $type['name'],
                    'description' => $type['description'],
                    'is_base_document' => $type['is_base_document'],
                    'requires_year' => $type['requires_year'],
                    'sort_order' => $sortOrder,
                ];

                /*
                 * `expiry_source` si riempie solo se manca.
                 *
                 * Stessa logica dei giorni di validita': se un operatore ha
                 * stabilito che un tipo scade sul documento, il seeder non
                 * deve riportarlo a «non scade». Ma una riga nata prima della
                 * colonna va completata, altrimenti resta muta proprio sul
                 * dato che serve a non archiviare documenti eterni.
                 */
                if (blank($existing->expiry_source)) {
                    $aggiornamento['expiry_source'] = $type['expiry_source'];
                }

                $existing->update($aggiornamento);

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
                'expiry_source' => DocumentType::EXPIRY_FIXED_DAYS,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                'code' => 'durc',
                'name' => 'DURC',
                'description' => 'Documento Unico di Regolarità Contributiva.',
                // DA VALIDARE CON SERENA.
                'default_validity_days' => 120,
                'expiry_source' => DocumentType::EXPIRY_FIXED_DAYS,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                'code' => 'bilancio',
                'name' => 'Bilancio d\'esercizio',
                'description' => 'Bilancio depositato, con nota integrativa se presente.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => true,
                'requires_year' => true,
            ],
            [
                'code' => 'dichiarazione_redditi',
                'name' => 'Dichiarazione dei redditi',
                'description' => 'Modello Redditi o Unico dell\'anno di riferimento.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => true,
                'requires_year' => true,
            ],
            [
                'code' => 'documento_identita_legale_rappresentante',
                'name' => 'Documento d\'identità del legale rappresentante',
                'description' => 'Carta d\'identità o passaporto in corso di validità. '
                    .'La scadenza è quella stampata sul documento e va trascritta: '
                    .'nessuna formula la può dedurre dalla data di emissione.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_ON_DOCUMENT,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                'code' => 'statuto',
                'name' => 'Statuto',
                'description' => 'Statuto vigente della società.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                'code' => 'atto_costitutivo',
                'name' => 'Atto costitutivo',
                'description' => null,
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                'code' => 'dichiarazione_dimensione_impresa',
                'name' => 'Dichiarazione di dimensione d\'impresa',
                'description' => 'Autocertificazione della dimensione, con imprese associate '
                    .'e collegate. Vale per la singola domanda: va rifatta a ogni nuovo '
                    .'bilancio approvato e a ogni variazione delle partecipazioni.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_PER_APPLICATION,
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
                'expiry_source' => DocumentType::EXPIRY_NONE,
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
                    .'con la durata. Idealmente accompagnato dalla planimetria dei locali. '
                    .'La scadenza è la fine del contratto, e va confrontata con la durata '
                    .'del vincolo del bando (per MiniPIA: fine investimento più 3 anni). '
                    .'Nessuna scadenza solo in caso di proprietà.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_ON_DOCUMENT,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                'code' => 'dichiarazione_de_minimis',
                'name' => 'Dichiarazione de minimis',
                /*
                 * Non è più l'autocertificazione degli aiuti ricevuti.
                 *
                 * Dal 01/07/2020 quella verifica si fa sul Registro Nazionale
                 * Aiuti e l'autocertificazione non è più dovuta. Resta la
                 * dichiarazione sul perimetro di impresa unica e sugli aiuti
                 * non ancora in RNA. La «Visura de minimis» RNA è più
                 * affidabile. Validato il 26/11/2026.
                 */
                'description' => 'Dichiarazione sul perimetro di impresa unica e sugli '
                    .'aiuti non ancora in RNA. Vale per la singola domanda. Dal '
                    .'01/07/2020 l\'autocertificazione degli aiuti ricevuti non è più '
                    .'dovuta: la verifica avviene sul Registro Nazionale Aiuti, e la '
                    .'Visura de minimis RNA è più affidabile.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_PER_APPLICATION,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'preventivo',
                'name' => 'Preventivo',
                'description' => 'Preventivo del fornitore per una voce del piano investimenti.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'fattura',
                'name' => 'Fattura',
                'description' => 'Fattura di acquisto (XML, P7M o PDF).',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'quietanza',
                'name' => 'Quietanza di pagamento',
                'description' => 'Ricevuta del bonifico o estratto conto con evidenza del pagamento.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'domanda_presentata',
                'name' => 'Domanda presentata',
                'description' => 'Copia della domanda inviata all\'ente: è la fonte del piano investimenti.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'provvedimento_concessione',
                'name' => 'Provvedimento di concessione',
                'description' => 'Atto con cui l\'ente concede l\'agevolazione.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'altro',
                'name' => 'Altro documento',
                'description' => 'Da usare quando il tipo non è in elenco. Meglio aggiungere un tipo nuovo.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
        ];
    }
}
