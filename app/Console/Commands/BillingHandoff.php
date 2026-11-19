<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPerTenant;
use App\Models\BillableItem;
use App\Services\Invoicing\Contracts\InvoicingGateway;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Consegna a FIANCA Hub le voci da fatturare.
 *
 * L'hub ha già il suo sistema fino all'emissione della fattura: la
 * piattaforma decide **cosa** va fatturato — il mandato, le condizioni
 * congelate, l'importo maturato — e lo consegna. Nessuna fattura si emette
 * qui.
 *
 * Finché l'hub non è collegato il comando non fallisce: dice che
 * l'integrazione manca e lascia le voci nell'elenco di ciò che va fatturato a
 * mano. Un comando che va in errore ogni notte per un'integrazione non ancora
 * attiva insegna a ignorare gli errori di quel comando.
 *
 * `--json` stampa il contenuto che verrebbe consegnato: serve a concordare il
 * formato con l'hub prima di collegarlo, e a fatturare a mano nel frattempo.
 */
#[Signature('fianca:billing-handoff
    {--json : Stampa le voci da consegnare invece di consegnarle}
    {--limit=100 : Quante voci al massimo}')]
#[Description('Consegna a FIANCA Hub le voci maturate da fatturare')]
class BillingHandoff extends Command
{
    use RunsPerTenant;

    public function handle(InvoicingGateway $gateway): int
    {
        return $this->eachTenant(fn (): int => $this->perStudio($gateway));
    }

    private function perStudio(InvoicingGateway $gateway): int
    {
        $voci = BillableItem::query()
            ->where('status', BillableItem::STATUS_PENDING)
            ->whereNull('invoiced_at')
            ->with(['client:id,company_name,vat_number,sdi_code,pec', 'mandate:id,code', 'application:id,code'])
            ->orderBy('due_at')
            ->limit((int) $this->option('limit'))
            ->get();

        if ($voci->isEmpty()) {
            $this->line('Niente da consegnare.');

            return self::SUCCESS;
        }

        if ($this->option('json')) {
            $this->line(json_encode(
                $voci->map(fn (BillableItem $item): array => $this->payload($item))->all(),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ));

            return self::SUCCESS;
        }

        if (! $gateway->isConfigured()) {
            $this->warn(sprintf(
                '%d voci pronte, ma la fatturazione non è collegata: restano da fatturare a mano.',
                $voci->count()
            ));
            $this->line('Per vedere cosa verrebbe consegnato: --json');

            return self::SUCCESS;
        }

        $consegnate = 0;
        $errori = [];

        foreach ($voci as $voce) {
            $esito = $gateway->send($voce);

            if (! $esito->delivered) {
                $errori[] = [$voce->description, $esito->message];

                continue;
            }

            /*
             * La voce passa a «fatturata» solo con un riferimento.
             *
             * Segnarla fatturata senza il numero della fattura la toglierebbe
             * dall'elenco senza lasciare il modo di ritrovarla: sparirebbe da
             * qui e non comparirebbe da nessun'altra parte.
             */
            $voce->update([
                'status' => BillableItem::STATUS_INVOICED,
                'invoiced_at' => now(),
                'invoice_reference' => $esito->reference,
            ]);

            $consegnate++;
        }

        $this->info(sprintf('%d voci consegnate.', $consegnate));

        if ($errori !== []) {
            $this->error(sprintf('%d non consegnate:', count($errori)));
            $this->table(['Voce', 'Motivo'], $errori);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Cosa viaggia verso l'hub.
     *
     * Il contenuto è quello che serve a emettere: chi, cosa, quanto, e da
     * dove viene il numero. La **spiegazione** del calcolo viaggia con
     * l'importo di proposito: in fattura ci finisce una cifra, e la domanda
     * «da dove esce» arriva sempre.
     *
     * @return array<string, mixed>
     */
    private function payload(BillableItem $item): array
    {
        return [
            'id' => $item->id,
            'tenant' => $item->tenant_id,
            'client' => [
                'id' => $item->client_id,
                'name' => $item->client->company_name ?? null,
                'vat_number' => $item->client->vat_number ?? null,
                'sdi_code' => $item->client->sdi_code ?? null,
                'pec' => $item->client->pec ?? null,
            ],
            'kind' => $item->kind,
            'kind_label' => $item->kindLabel(),
            'description' => $item->description,
            'amount' => $item->amount,
            'explanation' => $item->explanation,
            'due_at' => $item->due_at?->toDateString(),
            'mandate_code' => $item->mandate->code ?? null,
            'application_code' => $item->application->code ?? null,
        ];
    }
}
