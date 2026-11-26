<?php

namespace Database\Seeders;

use App\Models\TechnicalRequirementType;
use Illuminate\Database\Seeder;

/**
 * I titoli abilitativi piu' comuni, con la spiegazione per il cliente.
 *
 * ATTENZIONE: i GIORNI TIPICI sono indicazioni di esperienza, non impegni.
 * Dipendono dal Comune, dal periodo, dalla completezza della pratica. Stanno
 * qui perche' servono a pianificare, e un valore assente farebbe programmare
 * l'investimento senza tenerne conto - ma un numero preso per una promessa
 * farebbe programmare su un tempo che non e' quello. Per questo il campo si
 * chiama «tipici» e la pagina lo dice.
 *
 * `client_explanation` esiste perche' «SCIA» non vuol dire niente a chi non fa
 * questo lavoro: un elenco di sigle in Area Cliente si traduce in una
 * telefonata per ogni riga.
 *
 * Idempotente: si riconosce dal codice.
 */
class TechnicalRequirementTypeSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->types() as $ordine => $tipo) {
            TechnicalRequirementType::query()->updateOrCreate(
                ['code' => $tipo['code']],
                [
                    'name' => $tipo['name'],
                    'description' => $tipo['description'],
                    'client_explanation' => $tipo['client_explanation'],
                    'typical_days' => $tipo['typical_days'],
                    'sort_order' => $ordine,
                    'is_active' => true,
                ]
            );
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function types(): array
    {
        return [
            [
                'code' => 'scia',
                'name' => 'SCIA',
                'description' => 'Segnalazione certificata di inizio attivita\' edilizia. '
                    .'DA VALIDARE: quali interventi la richiedano dipende dall\'opera e dal '
                    .'regolamento comunale.',
                'client_explanation' => 'Una comunicazione al Comune per lavori che non '
                    .'richiedono un permesso: si presenta e si puo\' partire, salvo verifiche.',
                'typical_days' => 30,
            ],
            [
                'code' => 'permesso-di-costruire',
                'name' => 'Permesso di costruire',
                'description' => 'Per gli interventi di nuova costruzione o ristrutturazione '
                    .'pesante.',
                'client_explanation' => 'L\'autorizzazione del Comune per i lavori piu'."'".' '
                    .'importanti: va chiesta e ATTESA, non si parte prima.',
                'typical_days' => 120,
            ],
            [
                'code' => 'agibilita',
                'name' => 'Agibilita\'',
                'description' => 'Attesta che i locali si possono utilizzare. Spesso lunga: '
                    .'lo stato «presentato e protocollato» permette di proseguire in attesa.',
                'client_explanation' => 'Il certificato che dice che i locali si possono usare. '
                    .'Arriva dopo i lavori, e puo\' richiedere tempo.',
                'typical_days' => 120,
            ],
            [
                'code' => 'cpi',
                'name' => 'Certificato di prevenzione incendi',
                'description' => 'Richiesto sopra determinate soglie di attivita\'. '
                    .'DA VALIDARE: le soglie dipendono dall\'attivita\' svolta.',
                'client_explanation' => 'Il via libera dei Vigili del fuoco, necessario per '
                    .'alcune attivita\' in base a dimensioni e tipo di lavorazione.',
                'typical_days' => 90,
            ],
            [
                'code' => 'autorizzazione-paesaggistica',
                'name' => 'Autorizzazione paesaggistica',
                'description' => 'Per gli interventi in aree vincolate.',
                'client_explanation' => 'Serve quando l\'immobile e\' in una zona tutelata per '
                    .'il paesaggio: allunga i tempi e va chiesta prima dei lavori.',
                'typical_days' => 120,
            ],
            [
                'code' => 'cila',
                'name' => 'CILA',
                'description' => 'Comunicazione di inizio lavori asseverata, per gli interventi '
                    .'piu\' leggeri.',
                'client_explanation' => 'Una comunicazione al Comune per lavori leggeri, '
                    .'firmata da un tecnico.',
                'typical_days' => 15,
            ],
        ];
    }
}
