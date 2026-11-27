<?php

namespace App\Services\Grants;

use App\Models\InvestmentPlanVersion;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;

/**
 * Il piano investimenti su carta intestata.
 *
 * L'intestazione non è qui: arriva da `LetterheadService` attraverso il
 * partial condiviso, quindi segue lo studio corrente. Lo stesso documento
 * generato per due studi diversi esce con due intestazioni diverse senza che
 * questo servizio ne sappia niente.
 *
 * Raggruppato per capitolo, con il totale di ogni capitolo
 * -------------------------------------------------------
 * È il modo in cui il piano viene letto da chi istruisce la domanda: i tetti
 * e le quote minime dei bandi sono per capitolo, non per singola voce. Un
 * elenco piatto costringerebbe a sommare a mano proprio i numeri su cui si
 * decide l'ammissibilità.
 */
class InvestmentPlanExporter
{
    /**
     * I dati del documento, già formattati.
     *
     * Separati dal rendering per una ragione pratica: un test può controllare
     * i numeri senza aprire un PDF, e il PDF si verifica aprendolo davvero.
     *
     * @return array<string, mixed>
     */
    public function payload(InvestmentPlanVersion $version, ?User $actor = null): array
    {
        $version->loadMissing([
            'application.client:id,company_name',
            'application.program:id,name',
            'items.category',
            'items.supplier:id,name',
        ]);

        $application = $version->application;

        $perCapitolo = [];
        $totale = 0.0;

        foreach ($version->items as $item) {
            /*
             * Una voce senza capitolo non si perde per strada.
             *
             * Non dovrebbe esistere, ma se esistesse finirebbe fuori da ogni
             * gruppo e il totale del documento non tornerebbe con la somma
             * delle righe: meglio un gruppo «senza capitolo» visibile che una
             * riga sparita.
             */
            $codice = $item->category->id ?? 0;

            $perCapitolo[$codice] ??= [
                'name' => $item->category === null
                    ? 'Senza capitolo'
                    : trim($item->category->code.' — '.$item->category->name),
                'items' => [],
                'total' => 0.0,
            ];

            $importo = (float) $item->planned_amount;
            $totale += $importo;

            $perCapitolo[$codice]['total'] += $importo;
            $perCapitolo[$codice]['items'][] = [
                'description' => $item->description,
                'supplier' => $item->supplier?->name,
                'quote_reference' => $item->quote_reference,
                'notes' => $item->notes,
                'amount' => $importo,
                'amount_formatted' => $this->euro($importo),
            ];
        }

        $capitoli = array_map(function (array $capitolo): array {
            $capitolo['total_formatted'] = $this->euro($capitolo['total']);

            return $capitolo;
        }, array_values($perCapitolo));

        $richiesto = $application?->requested_aid_amount;

        return [
            'application' => [
                'code' => $application->code ?? '',
                'client_name' => $application->client->company_name ?? '',
                'program_name' => $application?->program?->name,
            ],
            'version' => [
                'number' => $version->version_number,
                'kind_label' => $version->kindLabel(),
                'is_draft' => (bool) $version->is_draft,
                'effective_from' => $version->effective_from?->format('d/m/Y') ?? '',
                'source_label' => $version->sourceLabel(),
            ],
            'chapters' => $capitoli,
            'totals' => [
                'investment' => round($totale, 2),
                'investment_formatted' => $this->euro($totale),
                'requested_aid_formatted' => $richiesto === null ? null : $this->euro((float) $richiesto),
            ],
            'generatedAt' => Carbon::now()->format('d/m/Y H:i'),
            'generatedBy' => $actor?->name,
        ];
    }

    /**
     * Il PDF, come stringa binaria.
     */
    /**
     * @param  array<string, mixed>|null  $clientMarks  timbro e firma già decifrati, SOLO da SignedModuleService
     */
    public function pdf(InvestmentPlanVersion $version, ?User $actor = null, ?array $clientMarks = null): string
    {
        $chroot = str_replace('\\', '/', (string) realpath(base_path('..')));

        return Pdf::loadView('pdf.investment-plan', $this->payload($version, $actor) + ['clientMarks' => $clientMarks])
            ->setPaper('a4', 'portrait')
            ->setOption('defaultFont', 'DejaVu Sans')
            ->setOption('isHtml5ParserEnabled', true)
            // Le immagini sono incorporate come data URI: niente rete.
            ->setOption('isRemoteEnabled', false)
            ->setOption('chroot', $chroot ?: base_path())
            ->output();
    }

    public function filename(InvestmentPlanVersion $version): string
    {
        $codice = $version->application->code ?? 'pratica';

        return sprintf(
            'piano-investimenti-%s-v%d.pdf',
            str_replace([' ', '/'], '-', mb_strtolower($codice)),
            $version->version_number
        );
    }

    private function euro(float $value): string
    {
        return number_format($value, 2, ',', '.').' €';
    }
}
