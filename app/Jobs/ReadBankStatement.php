<?php

namespace App\Jobs;

use App\Jobs\Concerns\UsesHubAiDelegation;
use App\Models\BankStatement;
use App\Services\Gemini\GeminiStatementExtractor;
use App\Services\Sales\StatementReconciliationService;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Legge l'estratto conto caricato e ne scrive le righe.
 *
 * In coda e non in linea: la lettura di un PDF di qualche pagina costa
 * decine di secondi, e chi carica il file non deve restare a guardare una
 * pagina che gira. Lo stato dell'estratto conto dice dove è arrivato.
 *
 * L'errore resta scritto
 * ----------------------
 * Se la lettura non riesce, l'estratto passa a «non leggibile» con il motivo.
 * Un job che fallisce in silenzio lascerebbe un estratto conto «in lettura»
 * per sempre, e chi lo ha caricato aspetterebbe righe che non arrivano.
 */
class ReadBankStatement implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use UsesHubAiDelegation;

    public function __construct(public int $statementId) {}

    public function handle(
        GeminiStatementExtractor $extractor,
        StatementReconciliationService $reconciliation,
    ): void {
        /** @var BankStatement|null $statement */
        $statement = BankStatement::withoutTenancy()->find($this->statementId);

        if ($statement === null) {
            return;
        }

        /*
         * Il job gira nel contesto dello studio dell'estratto conto.
         *
         * Senza, le voci da incassare cercate dall'abbinamento sarebbero
         * quelle di nessuno studio - cioè nessuna - e ogni riga risulterebbe
         * senza corrispondenza.
         */
        app(TenantRuntime::class)->forTenant((string) $statement->tenant_id, function () use (
            $statement,
            $extractor,
            $reconciliation
        ): void {
            $this->read($statement, $extractor, $reconciliation);
        });
    }

    private function read(
        BankStatement $statement,
        GeminiStatementExtractor $extractor,
        StatementReconciliationService $reconciliation,
    ): void {
        if (! (bool) config('fianca.statement_reading.ai_enabled', true)) {
            $statement->update([
                'status' => BankStatement::STATUS_FAILED,
                'error' => 'La lettura automatica degli estratti conto è disattivata. '
                    .'Le righe si possono inserire a mano: l\'abbinamento funziona comunque, '
                    .'perché non lo fa l\'AI.',
            ]);

            return;
        }

        try {
            $disk = Storage::disk($statement->disk);

            if (! $disk->exists($statement->path)) {
                $statement->update([
                    'status' => BankStatement::STATUS_FAILED,
                    'error' => 'Il file non si trova più nell\'archivio.',
                ]);

                return;
            }

            $righe = $extractor->extract([
                'mime_type' => 'application/pdf',
                'content' => (string) $disk->get($statement->path),
            ]);

            if ($righe === null || $righe === []) {
                $statement->update([
                    'status' => BankStatement::STATUS_FAILED,
                    'error' => 'Non è stato possibile leggere i movimenti da questo PDF. '
                        .'Se è un estratto conto scansionato, la lettura può non riuscire: '
                        .'le righe si possono inserire a mano.',
                ]);

                return;
            }

            $reconciliation->storeLines($statement, $righe);
        } catch (Throwable $exception) {
            Log::warning('[Estratto conto] Lettura non riuscita.', [
                'statement_id' => $statement->id,
                'message' => $exception->getMessage(),
            ]);

            $statement->update([
                'status' => BankStatement::STATUS_FAILED,
                'error' => 'Lettura non riuscita: '.$exception->getMessage(),
            ]);
        }
    }
}
