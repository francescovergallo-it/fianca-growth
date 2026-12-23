<?php

namespace App\Http\Resources\ClientArea;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use RuntimeException;

/**
 * Base delle risposte verso l'Area Cliente.
 *
 * Qui non si serializza un modello: si costruisce un payload da
 * un'**allowlist** esplicita. La differenza non è stilistica.
 *
 * Con una denylist, ogni colonna aggiunta in futuro a `grant_applications` o
 * `expenses` finirebbe automaticamente sotto gli occhi del cliente, e nessuno
 * se ne accorgerebbe: il giorno in cui si aggiunge `internal_margin` o
 * `ai_analysis`, quel dato esce. Con un'allowlist, una colonna nuova non
 * esce finché qualcuno non la nomina qui.
 *
 * `forbiddenKeys()` è la seconda rete: elenca ciò che non deve comparire in
 * NESSUNA risposta dell'Area Cliente, e un test di sicurezza attraversa
 * ricorsivamente ogni payload per verificarlo.
 */
abstract class ClientAreaResource extends JsonResource
{
    /**
     * Campi che non devono comparire in nessuna risposta dell'Area Cliente.
     *
     * L'elenco è deliberatamente generoso: contiene anche nomi che oggi
     * nessuna resource produce, perché il suo scopo è far fallire il test il
     * giorno in cui qualcuno li aggiungesse per distrazione.
     *
     * @return array<int, string>
     */
    public static function forbiddenKeys(): array
    {
        return [
            // Note e valutazioni interne dello studio.
            'internal_notes',
            'notes',
            'staff_message',
            'resolution_note',
            'discard_reason',
            'suggestion_reason',
            'suggestion_confidence',
            'suggestion_source',
            'suggested_category_id',

            // Lavoro e costi dello studio.
            'hours',
            'total_hours',
            'time_entries',
            'intervention_amount',
            'consultant_notes',
            'workers',

            // Analisi AI e dati tecnici.
            'ai_interactions',
            'ai_analysis',
            'grant_practice_analysis_status',
            'grant_practice_analysis_error',
            'scan_result',
            'scan_status',

            // Percorsi su disco e riferimenti di storage.
            'path',
            'disk',
            'storage_path',
            'file_hash',
            'google_drive_folder_id',
            'google_drive_file_id',
            'drive_copy',
            'drive_file_id',

            // Punteggi e motivazioni del matcher: al cliente arriva il
            // messaggio scritto da una persona, non il punteggio.
            'score',
            'reasons',

            // Identità di altri soggetti e tracciamento interno.
            'tenant_id',
            'created_by',
            'updated_by',
            'owner_user_id',
            'assigned_to',
            'approved_by',
            'sent_by',
            'confirmed_by',
            'verified_by',
            'uploaded_by',
            'generated_by',
            'resolved_by',
            'validated_by',
        ];
    }

    /**
     * Il payload, dall'allowlist.
     *
     * @return array<string, mixed>
     */
    abstract protected function allowed(): array;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payload = $this->allowed();

        /*
         * Controllo in esecuzione, non solo nei test.
         *
         * Un payload che contiene una chiave vietata è un errore di
         * programmazione, e deve fermarsi qui invece di arrivare al browser
         * del cliente. In produzione una risposta mancante si nota subito; un
         * dato uscito di troppo no.
         */
        $leaked = array_intersect(array_keys($payload), self::forbiddenKeys());

        if ($leaked !== []) {
            throw new RuntimeException(sprintf(
                '%s esporrebbe campi riservati verso l\'Area Cliente: %s.',
                static::class,
                implode(', ', $leaked)
            ));
        }

        return $payload;
    }
}
