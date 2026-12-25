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
                // Non toccare default_validity_days: se lo studio l'ha corretto,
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

            /*
             * `is_versioned` solo alla creazione: dopo, il dato è del catalogo,
             * e il seeder non deve riportarlo al valore di partenza.
             */
            DocumentType::query()->create($type + [
                'sort_order' => $sortOrder,
                'is_versioned' => ! in_array($type['code'], DocumentType::ACCUMULATING_CODES, true),
            ]);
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
                // DA VALIDARE SU FONTE: molti bandi chiedono la visura con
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
                // DA VALIDARE SU FONTE.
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
                 * merito. [DA VALIDARE SU FONTE]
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
            /*
             * I documenti che mancavano all'elenco.
             *
             * Dal registro di validazione del 26/11/2026, sezione 5.
             * L'elenco è dichiarato NON esaustivo — la modulistica completa
             * non è stata letta — quindi aggiungerne altri è normale e non
             * significa che questi siano sbagliati.
             *
             * Dove la validità non è nota NON si inventa un numero di giorni:
             * resta `none`, con il motivo nella descrizione. Un «180 giorni»
             * messo a caso diventa un avviso di scadenza che non esiste, e
             * dopo il terzo avviso falso nessuno guarda più gli avvisi.
             */
            [
                /*
                 * La Visura de minimis del RNA.
                 *
                 * Chi ha validato la indica come PIÙ AFFIDABILE
                 * dell'autocertificazione: dal 01/07/2020 la verifica degli
                 * importi si fa sul Registro Nazionale Aiuti.
                 *
                 * Quanto debba essere recente è una NOSTRA regola operativa,
                 * come per la Centrale dei Rischi, e non è ancora decisa.
                 */
                'code' => 'visura_de_minimis_rna',
                'name' => 'Visura de minimis (RNA)',
                'description' => 'Estratto del Registro Nazionale Aiuti con gli aiuti in '
                    .'de minimis dell\'impresa unica. Più affidabile '
                    .'dell\'autocertificazione. Quanto debba essere recente è una scelta '
                    .'dello studio, ancora da stabilire.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                'code' => 'dichiarazione_requisiti',
                'name' => 'Dichiarazione sostitutiva sui requisiti',
                'description' => 'Autocertificazione del possesso dei requisiti di accesso '
                    .'richiesti dall\'Avviso. Vale per la singola domanda.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_PER_APPLICATION,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                /*
                 * DNSH: la soglia sta nella descrizione, non nel codice.
                 *
                 * Fino a 250.000 euro di investimenti produttivi basta la
                 * dichiarazione; oltre servono matrice ambientale, check list
                 * e relazione sulla verifica climatica. È una regola
                 * dell'Avviso, quindi un dato da bando e non una costante:
                 * scritta qui aiuta chi carica senza decidere al posto suo.
                 */
                'code' => 'dichiarazione_dnsh',
                'name' => 'Dichiarazione DNSH',
                'description' => 'Dichiarazione «Do No Significant Harm». Per MiniPIA basta '
                    .'fino a 250.000 euro di investimenti produttivi: oltre servono matrice '
                    .'ambientale, check list e relazione sulla verifica climatica. Vale per '
                    .'la singola domanda.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_PER_APPLICATION,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'matrice_ambientale',
                'name' => 'Matrice ambientale DNSH',
                'description' => 'Richiesta sopra i 250.000 euro di investimenti produttivi, '
                    .'in alternativa alla sola dichiarazione DNSH.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_PER_APPLICATION,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'verifica_climatica',
                'name' => 'Check list e relazione sulla verifica climatica',
                'description' => 'Accompagna la matrice ambientale sopra i 250.000 euro di '
                    .'investimenti produttivi.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_PER_APPLICATION,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'relazione_tecnico_estimativa',
                'name' => 'Relazione tecnico-estimativa asseverata',
                'description' => 'Asseverata da un tecnico abilitato. Riferita al singolo '
                    .'intervento.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'computo_metrico',
                'name' => 'Computo metrico',
                'description' => 'Redatto sul Prezziario della Regione Puglia. Riferito al '
                    .'singolo intervento.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                /*
                 * Perizia giurata per forniture da collegate.
                 *
                 * Serve quando il fornitore è una società collegata: senza, la
                 * spesa non è ammissibile. Ora che le collegate sono
                 * classificate (CompanyAggregationService) il caso si
                 * riconosce, ma l'automatismo non c'è ancora: per adesso lo
                 * dice la descrizione a chi carica.
                 */
                'code' => 'perizia_giurata_collegate',
                'name' => 'Perizia giurata (forniture da collegate)',
                'description' => 'Obbligatoria quando il fornitore è una società collegata: '
                    .'senza, la spesa non è ammissibile.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'cv_consulente',
                'name' => 'CV del consulente',
                'description' => 'Curriculum del consulente le cui prestazioni entrano nel '
                    .'piano delle spese.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                /*
                 * Delibera del finanziamento bancario.
                 *
                 * Ha una validità scritta sopra, e spesso breve: una delibera
                 * scaduta non dimostra la copertura finanziaria, che è uno dei
                 * requisiti su cui le domande cadono. Per i casi senza termine
                 * c'è la dichiarazione esplicita «non ha scadenza» nel modulo
                 * di caricamento.
                 */
                'code' => 'delibera_finanziamento',
                'name' => 'Delibera del finanziamento bancario',
                'description' => 'Delibera della banca sul finanziamento a copertura '
                    .'dell\'investimento. La validità è quella scritta sulla delibera: '
                    .'scaduta, non dimostra più la copertura finanziaria.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_ON_DOCUMENT,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'libro_soci',
                'name' => 'Libro soci',
                'description' => 'Serve a ricostruire la compagine e i rapporti con associate '
                    .'e collegate, da cui dipende la dimensione d\'impresa.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                /*
                 * Bilancio di un'associata o collegata.
                 *
                 * Tipo a sé stante e non «bilancio»: i dati di gruppo si
                 * aggregano per esercizio, e il bilancio di un'altra società
                 * archiviato come bilancio del cliente falserebbe il calcolo
                 * dimensionale invece di alimentarlo.
                 */
                'code' => 'bilancio_collegata',
                'name' => 'Bilancio di associata o collegata',
                'description' => 'Bilancio di una società associata o collegata, per '
                    .'esercizio. Serve all\'aggregazione dei dati di gruppo: senza, la '
                    .'dimensione d\'impresa resta quella della singola azienda.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => true,
                'requires_year' => true,
            ],
            [
                /*
                 * Le attestazioni per le premialità.
                 *
                 * Non sono requisiti di accesso: aggiungono punteggio. Ma una
                 * attestazione scaduta il punteggio non lo dà, e scade a una
                 * data scritta sopra.
                 */
                'code' => 'rating_legalita',
                'name' => 'Rating di legalità',
                'description' => 'Attestazione AGCM, con la scadenza scritta sopra. Vale per '
                    .'le premialità di punteggio, non come requisito di accesso.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_ON_DOCUMENT,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                'code' => 'certificazione_parita_genere',
                'name' => 'Certificazione per la parità di genere',
                'description' => 'UNI/PdR 125:2022. La scadenza è quella scritta sul '
                    .'certificato. Vale per le premialità di punteggio.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_ON_DOCUMENT,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            [
                'code' => 'societa_benefit',
                'name' => 'Qualifica di società benefit',
                'description' => 'Risulta dallo statuto e dalla relazione annuale di impatto: '
                    .'non ha una scadenza propria. Vale per le premialità di punteggio.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => true,
                'requires_year' => false,
            ],
            /*
             * I documenti del CICLO DI UNA SPESA.
             *
             * Dal brief sulla rendicontazione (§2.1). Nessuno di questi ha una
             * scadenza: sono prove di fatti avvenuti in una data, e una
             * «scadenza» su una contabile di bonifico non vorrebbe dire niente
             * — il bonifico è stato eseguito, e quello resta vero.
             */
            [
                'code' => 'accettazione_preventivo',
                'name' => 'Accettazione del preventivo',
                'description' => 'Preventivo controfirmato o lettera di accettazione. È il documento '
                    .'che dimostra l\'impegno di spesa, e la sua data deve essere successiva alla '
                    .'domanda: il preventivo da solo può essere datato prima.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'conferma_ordine',
                'name' => 'Conferma d\'ordine',
                'description' => 'In alternativa al contratto o al preventivo accettato.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'ddt',
                'name' => 'DDT (documento di trasporto)',
                'description' => 'Prova della consegna. Richiesto per i beni fisici, non per '
                    .'servizi e software.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'fattura_accompagnatoria',
                'name' => 'Fattura accompagnatoria',
                'description' => 'Vale anche come documento di trasporto: sostituisce il DDT, '
                    .'non si aggiunge.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'contabile_bonifico',
                'name' => 'Contabile del bonifico',
                'description' => 'Prova del pagamento ESEGUITO, con CRO/TRN. Una disposizione '
                    .'inserita e non ancora eseguita non vale come prova.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'estratto_conto',
                'name' => 'Estratto conto',
                'description' => 'Estratto conto UFFICIALE della banca, non una lista movimenti, '
                    .'con il movimento della pratica evidenziato e gli altri oscurati. '
                    .'Documento sensibile: accesso limitato e download registrato.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'liberatoria_fornitore',
                'name' => 'Liberatoria del fornitore',
                'description' => 'Dichiarazione del fornitore di aver ricevuto il pagamento. '
                    .'Buona prassi; l\'obbligatorietà dipende dal bando.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'contratto_leasing',
                'name' => 'Contratto di leasing',
                'description' => 'Il piano canoni deve risultare dal contratto: se manca, '
                    .'il ciclo non si può chiudere.',
                'default_validity_days' => null,
                'expiry_source' => DocumentType::EXPIRY_NONE,
                'is_base_document' => false,
                'requires_year' => false,
            ],
            [
                'code' => 'piano_rate',
                'name' => 'Piano rate',
                'description' => 'Numero, data e importo dei canoni.',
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
