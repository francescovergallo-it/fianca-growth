<?php

namespace App\Services\ClientArea;

use App\Enums\GrantApplicationStatus;
use App\Enums\GrantDeadlineType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Una pratica in tre risposte per il cliente: che cosa faccio adesso, entro
 * quando, a che punto sono i documenti.
 *
 * Home e pagina della pratica passano da qui, così non dicono due cose diverse.
 */
class ApplicationOutlook
{
    /**
     * @param  Collection<int, GrantApplicationDocument>  $documents  solo quelli delle fasi aperte
     * @return array{next_step: string, needs_client: bool, deadline: array{label: string, date: string, is_late: bool}|null, documents: array{total: int, accepted: int, in_review: int}|null}
     */
    public function for(GrantApplication $application, Collection $documents): array
    {
        $mandatory = $documents->where('is_mandatory', true);
        $toSend = $mandatory->filter(fn (GrantApplicationDocument $document): bool => $document->needsUpload());
        $inReview = $mandatory->where('status', GrantApplicationDocument::STATUS_PROVIDED)->count();
        $isOpen = $application->status->isOpen();

        return [
            'next_step' => $this->nextStep($application, $toSend, $inReview),
            'needs_client' => $isOpen && ($toSend->isNotEmpty() || $this->awaitsInvoices($application)),
            'deadline' => $isOpen ? $this->deadline($application, $toSend) : null,
            'documents' => ! $isOpen || $mandatory->isEmpty() ? null : [
                'total' => $mandatory->count(),
                'accepted' => $mandatory->filter(fn (GrantApplicationDocument $document): bool => $document->isSatisfied())->count(),
                'in_review' => $inReview,
            ],
        ];
    }

    /** @param  Collection<int, GrantApplicationDocument>  $toSend */
    private function nextStep(GrantApplication $application, Collection $toSend, int $inReview): string
    {
        if (! $application->status->isOpen()) {
            return 'Per ora non serve altro da parte vostra.';
        }

        if ($toSend->isNotEmpty()) {
            $names = $toSend->take(3)->map(fn (GrantApplicationDocument $document): string => $document->displayTitle())->implode(', ');
            $others = $toSend->count() - 3;

            return 'Mandateci: '.$names.match (true) {
                $others === 1 => ' e un altro documento.',
                $others > 1 => " e altri {$others} documenti.",
                default => '.',
            };
        }

        if ($this->awaitsInvoices($application)) {
            return 'Mano a mano che arrivano le fatture degli acquisti, caricatele qui con la prova del pagamento.';
        }

        // Si dice anche quando non serve niente: il silenzio sembra un guasto.
        return $inReview > 0
            ? 'Per ora non dovete fare niente: stiamo controllando i documenti che ci avete mandato.'
            : 'Per ora non dovete fare niente: se serve qualcosa vi avvisiamo.';
    }

    /** Dopo l'erogazione non ci sono più fatture da mandare. */
    private function awaitsInvoices(GrantApplication $application): bool
    {
        return in_array($application->status, [
            GrantApplicationStatus::Ammessa,
            GrantApplicationStatus::InRealizzazione,
            GrantApplicationStatus::SalInCorso,
            GrantApplicationStatus::RendicontazioneFinale,
        ], true);
    }

    /**
     * La prima data che riguarda il cliente. Una data passata si mostra solo
     * se è di un documento che manca ancora.
     *
     * @param  Collection<int, GrantApplicationDocument>  $toSend
     * @return array{label: string, date: string, is_late: bool}|null
     */
    private function deadline(GrantApplication $application, Collection $toSend): ?array
    {
        $today = Carbon::today();
        $dates = $toSend
            ->filter(fn (GrantApplicationDocument $document): bool => $document->due_date !== null)
            ->map(fn (GrantApplicationDocument $document): array => [$document->due_date, 'Documento da mandare: '.$document->displayTitle()])
            ->values();

        $others = $application->status->isGranted()
            ? [
                [$application->investment_end_date, 'Termine per gli acquisti'],
                [$application->final_reporting_due_date, 'Termine per il rendiconto finale'],
            ]
            : [[$this->windowClosesAt($application), 'Chiusura delle domande']];

        foreach ($others as [$date, $label]) {
            if ($date !== null && $date->gte($today)) {
                $dates->push([$date, $label]);
            }
        }

        $first = $dates->sortBy(fn (array $row): int => $row[0]->getTimestamp())->first();

        return $first === null ? null : [
            'label' => $first[1],
            'date' => $first[0]->toDateString(),
            'is_late' => $first[0]->lt($today),
        ];
    }

    /** Solo prima dell'invio, e solo se le fonti concordano sulla data. */
    private function windowClosesAt(GrantApplication $application): ?Carbon
    {
        $beforeSubmission = in_array($application->status, [
            GrantApplicationStatus::Richiesta,
            GrantApplicationStatus::ValutazionePreliminare,
            GrantApplicationStatus::InPreparazione,
        ], true);

        return $beforeSubmission && $application->program?->deadlineType() !== GrantDeadlineType::Conflicting
            ? $application->program?->window_closes_at
            : null;
    }
}
