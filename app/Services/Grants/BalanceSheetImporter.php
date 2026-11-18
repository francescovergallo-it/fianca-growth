<?php

namespace App\Services\Grants;

use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\ClientFinancial;
use App\Models\User;
use App\Services\Gemini\GeminiBalanceSheetExtractor;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Riempie lo storico dei bilanci da un documento caricato.
 *
 * **Un dato confermato non si sovrascrive.** È la regola che tiene in piedi
 * tutto il resto: se qualcuno ha digitato il fatturato 2024 guardando il
 * bilancio, e poi un collega carica il PDF, l'estrazione **non** deve
 * sostituire un numero verificato con uno letto da un modello. Le differenze
 * si segnalano e si decide a mano.
 *
 * `upsertFinancial()` fa `updateOrCreate` ed è giusto così per il percorso
 * manuale — una persona che corregge un anno deve poterlo fare. È qui che la
 * regola va applicata, perché è qui che il dato non viene da una persona.
 *
 * Niente entra in uso senza conferma
 * ----------------------------------
 * Le righe nascono con `source = ai_extraction` e senza conferma, e
 * `ClientFinancial::isUsableForSizing()` le rifiuta: una classe dimensionale
 * sbagliata cambia l'intensità di aiuto, e l'errore emergerebbe solo dal
 * provvedimento.
 */
class BalanceSheetImporter
{
    public function __construct(
        private readonly GeminiBalanceSheetExtractor $extractor,
        private readonly CompanyProfileService $profile,
    ) {}

    /**
     * Legge il documento e scrive gli esercizi che si possono scrivere.
     *
     * @return array{
     *     created: array<int, int>,
     *     updated: array<int, int>,
     *     protected: array<int, array<string, mixed>>,
     *     model: string|null
     * }
     *
     * @throws RuntimeException quando manca il consenso o il documento non è leggibile
     */
    public function import(Client $client, ClientDocument $document, User $actor): array
    {
        if (! $client->ai_processing_consent) {
            throw new RuntimeException(sprintf(
                'Per leggere il bilancio serve il consenso al trattamento tramite AI di %s: '
                .'il documento viene mandato intero e non è mascherabile. Puoi raccoglierlo '
                .'dalla scheda azienda, oppure inserire i dati a mano.',
                $client->company_name
            ));
        }

        $contenuto = $this->readDocument($document);

        $dati = $this->extractor->extract([
            'mime_type' => $document->mime_type ?: 'application/pdf',
            'content' => $contenuto,
        ], $client);

        if ($dati === null) {
            throw new RuntimeException(
                'Non è stato possibile leggere i dati di bilancio dal documento. '
                .'Inseriscili a mano: fatturato, totale attivo e ULA sono i tre valori '
                .'che determinano la classe dimensionale.'
            );
        }

        $creati = [];
        $aggiornati = [];
        $protetti = [];

        foreach ($dati['years'] as $esercizio) {
            $anno = (int) $esercizio['year'];

            $esistente = ClientFinancial::query()
                ->where('client_id', $client->id)
                ->where('year', $anno)
                ->first();

            if ($esistente !== null && $esistente->confirmed_at !== null) {
                /*
                 * Confermato: non si tocca.
                 *
                 * Le differenze si riportano, così chi guarda decide. Una
                 * sostituzione silenziosa cambierebbe la classe dimensionale
                 * senza che nessuno l'abbia deciso.
                 */
                $differenze = $this->differences($esistente, $esercizio);

                if ($differenze !== []) {
                    $protetti[] = [
                        'year' => $anno,
                        'differences' => $differenze,
                    ];
                }

                continue;
            }

            $nuovo = $esistente === null;

            $this->profile->upsertFinancial(
                $client,
                $anno,
                [
                    'revenue' => $esercizio['revenue'],
                    'balance_sheet_total' => $esercizio['balance_sheet_total'],
                    'employees_ula' => $esercizio['employees_ula'],
                    'net_profit' => $esercizio['net_profit'],
                    'source' => ClientFinancial::SOURCE_AI,
                    'extracted_from_document_id' => $document->id,
                    'notes' => $this->notes($document, $dati),
                ],
                $actor
            );

            $nuovo ? $creati[] = $anno : $aggiornati[] = $anno;
        }

        return [
            'created' => $creati,
            'updated' => $aggiornati,
            'protected' => $protetti,
            'model' => is_string($dati['_model'] ?? null) ? $dati['_model'] : null,
        ];
    }

    /**
     * Le differenze fra il dato confermato e quello estratto.
     *
     * Solo sui valori che l'estrazione ha trovato: un `null` non è un
     * disaccordo, è un dato che nel documento non si leggeva.
     *
     * @param  array<string, mixed>  $esercizio
     * @return array<int, string>
     */
    private function differences(ClientFinancial $esistente, array $esercizio): array
    {
        $etichette = [
            'revenue' => 'Fatturato',
            'balance_sheet_total' => 'Totale attivo',
            'employees_ula' => 'ULA',
            'net_profit' => 'Utile',
        ];

        $differenze = [];

        foreach ($etichette as $campo => $etichetta) {
            $estratto = $esercizio[$campo] ?? null;

            if ($estratto === null) {
                continue;
            }

            $confermato = $esistente->{$campo};

            if ($confermato === null) {
                $differenze[] = sprintf(
                    '%s: non valorizzato, nel documento %s',
                    $etichetta,
                    $this->format($estratto)
                );

                continue;
            }

            // Un centesimo di tolleranza: oltre, è un disaccordo vero.
            if (abs((float) $confermato - (float) $estratto) > 0.01) {
                $differenze[] = sprintf(
                    '%s: confermato %s, nel documento %s',
                    $etichetta,
                    $this->format((float) $confermato),
                    $this->format((float) $estratto)
                );
            }
        }

        return $differenze;
    }

    private function format(float $valore): string
    {
        return number_format($valore, 2, ',', '.');
    }

    /**
     * @param  array<string, mixed>  $dati
     */
    private function notes(ClientDocument $document, array $dati): string
    {
        return implode("\n", array_filter([
            'Estratto automaticamente da: '.($document->original_filename ?: 'documento #'.$document->id),
            'DA CONFERMARE confrontando i valori con il bilancio: finché non è confermato, '
            .'questo dato non viene usato per la classe dimensionale.',
            is_string($dati['_model'] ?? null) ? 'Modello: '.$dati['_model'] : null,
        ]));
    }

    /**
     * Il contenuto del documento dal disco privato.
     */
    private function readDocument(ClientDocument $document): string
    {
        $disk = $document->disk ?: (string) config('finanza.documents.disk', 'local');
        $path = (string) $document->path;

        if ($path === '' || ! Storage::disk($disk)->exists($path)) {
            throw new RuntimeException(
                'Il file del documento non si trova sul disco: non si può rileggere.'
            );
        }

        return (string) Storage::disk($disk)->get($path);
    }
}
