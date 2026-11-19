<?php

namespace Database\Seeders;

use App\Models\WorkItemTemplate;
use Illuminate\Database\Seeder;

/**
 * Un punto di partenza per le attività dell'istruttoria.
 *
 * **Non è il processo dello studio**: è lo scheletro comune a quasi ogni
 * pratica di finanza agevolata, pensato per essere modificato. I pesi e i
 * giorni di anticipo sono stime da calibrare su come si lavora davvero — e
 * sbagliati non fanno danni normativi, fanno solo scadenze che non tornano
 * con la realtà.
 *
 * Idempotente: si riconosce dal titolo, quindi rieseguirlo non duplica e non
 * sovrascrive i pesi che qualcuno ha corretto.
 *
 * Template **generici** (nessun bando): valgono quando il bando non ha i
 * suoi. Un bando con attività proprie li ignora del tutto.
 */
class WorkItemTemplateSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->templates() as $sortOrder => $template) {
            $esistente = WorkItemTemplate::withoutTenancy()
                ->whereNull('grant_program_id')
                ->where('title', $template['title'])
                ->first();

            if ($esistente !== null) {
                // Non si toccano peso e giorni: se sono stati corretti, la
                // correzione vale più del valore di partenza.
                continue;
            }

            WorkItemTemplate::query()->create($template + [
                'tenant_id' => (string) config('fianca.default_tenant', 'default'),
                'grant_program_id' => null,
                'sort_order' => $sortOrder,
                'is_active' => true,
            ]);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function templates(): array
    {
        return [
            [
                'title' => 'Raccolta documenti del cliente',
                'description' => 'Verificare cosa manca in archivio e chiederlo con una scadenza. '
                    .'I documenti richiesti si tracciano dal registro della scheda azienda.',
                'category' => 'documentazione',
                'weight' => 5,
                'days_before_reference' => 30,
            ],
            [
                'title' => 'Verifica dei requisiti di ammissibilità',
                'description' => 'Dimensione d\'impresa, ATECO, territorio, capienza de minimis. '
                    .'Le prime tre si leggono dalla scheda; la capienza dalla sezione aiuti.',
                'category' => 'istruttoria',
                'weight' => 3,
                'days_before_reference' => 25,
            ],
            [
                'title' => 'Piano degli investimenti',
                'description' => 'Preventivi, capitoli di spesa, importi. Si può importare da Excel.',
                'category' => 'istruttoria',
                'weight' => 8,
                'days_before_reference' => 20,
            ],
            [
                'title' => 'Compilazione della modulistica',
                'description' => 'Gli allegati del bando, compilati con i dati della scheda azienda.',
                'category' => 'compilazione',
                'weight' => 8,
                'days_before_reference' => 10,
            ],
            [
                'title' => 'Controllo prima del protocollo',
                'description' => 'Riepilogo di cosa si sta per presentare: documenti allegati, '
                    .'importi, dichiarazioni. È l\'ultimo momento in cui un errore costa poco.',
                'category' => 'controllo',
                'weight' => 3,
                'days_before_reference' => 3,
            ],
            [
                'title' => 'Protocollo e conferma al cliente',
                'description' => 'Caricamento sulla piattaforma dell\'ente e comunicazione del '
                    .'numero di protocollo al cliente.',
                'category' => 'protocollo',
                'weight' => 2,
                'days_before_reference' => 0,
            ],
        ];
    }
}
