<?php

namespace App\Services\Grants;

use App\Enums\GrantApplicationStatus as Status;
use App\Enums\GrantPhase;
use App\Models\GrantApplication;
use App\Services\Mandates\MandateService;

/**
 * Transizioni ammesse del ciclo di vita della pratica, e le condizioni da
 * soddisfare per compierle.
 *
 * Sta in una classe sua e non nei controller per una ragione pratica: le
 * transizioni si attraversano da più punti — pagina pratica, conversione di
 * un'opportunità, azione del cliente, comando schedulato — e se le regole
 * fossero sparse nei controller basterebbe un punto dimenticato per avere una
 * pratica «presentata» senza i documenti obbligatori.
 *
 * Le precondizioni NON sono vincoli normativi: sono controlli di coerenza
 * interna (la domanda non si dichiara presentata se mancano i documenti che
 * il bando chiede per quella fase). I numeri dei bandi restano nel catalogo.
 */
class GrantApplicationStateMachine
{
    public function __construct(
        private readonly CompassService $compass,
        private readonly GrantPhaseService $phases,
        private readonly ClosingCheck $closing,
    ) {}

    /**
     * Mappa delle transizioni ammesse.
     *
     * @return array<string, array<int, Status>>
     */
    public static function transitions(): array
    {
        return [
            Status::Richiesta->value => [
                Status::ValutazionePreliminare,
                Status::Archiviata,
                Status::Rinunciata,
            ],
            Status::ValutazionePreliminare->value => [
                Status::InPreparazione,
                Status::Archiviata,
                Status::Rinunciata,
            ],
            Status::InPreparazione->value => [
                Status::Presentata,
                Status::Archiviata,
                Status::Rinunciata,
            ],
            Status::Presentata->value => [
                Status::InIstruttoria,
                // L'ente può rispondere subito, senza un'istruttoria
                // formalmente comunicata.
                Status::Ammessa,
                Status::NonAmmessa,
                Status::Rinunciata,
            ],
            Status::InIstruttoria->value => [
                Status::Ammessa,
                Status::NonAmmessa,
                Status::Rinunciata,
            ],
            Status::Ammessa->value => [
                Status::InRealizzazione,
                Status::Rinunciata,
            ],
            Status::NonAmmessa->value => [
                Status::Archiviata,
                // Un ricorso accolto riporta la pratica in istruttoria.
                Status::InIstruttoria,
            ],
            Status::InRealizzazione->value => [
                Status::SalInCorso,
                Status::RendicontazioneFinale,
                Status::Rinunciata,
            ],
            // Dal SAL si torna in realizzazione: i SAL sono più di uno.
            Status::SalInCorso->value => [
                Status::InRealizzazione,
                Status::RendicontazioneFinale,
            ],
            Status::RendicontazioneFinale->value => [
                Status::Erogata,
                // L'ente può chiedere integrazioni e la pratica torna indietro.
                Status::InRealizzazione,
            ],
            Status::Erogata->value => [
                Status::Chiusa,
            ],
            Status::Chiusa->value => [
                Status::Archiviata,
            ],
            Status::Archiviata->value => [],
            Status::Rinunciata->value => [],
        ];
    }

    /**
     * Stati raggiungibili da quello attuale.
     *
     * @return array<int, Status>
     */
    public function allowedFrom(Status $current): array
    {
        return self::transitions()[$current->value] ?? [];
    }

    public function canTransition(Status $from, Status $to): bool
    {
        foreach ($this->allowedFrom($from) as $allowed) {
            if ($allowed === $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * Motivi per cui la transizione non si può compiere ORA.
     *
     * Restituisce un elenco vuoto quando la transizione è possibile. Elenco e
     * non booleano perché all'operatore serve sapere cosa manca, non solo che
     * manca qualcosa.
     *
     * @return array<int, string>
     */
    public function blockers(GrantApplication $application, Status $to): array
    {
        $from = $application->status;

        if ($from === $to) {
            return ['La pratica è già in questo stato.'];
        }

        if (! $this->canTransition($from, $to)) {
            return [sprintf(
                'Non si passa da «%s» a «%s».',
                $from->label(),
                $to->label()
            )];
        }

        return match ($to) {
            Status::Presentata => $this->blockersForSubmission($application),
            Status::Ammessa => $this->blockersForApproval($application),
            Status::InRealizzazione => $this->blockersForExecution($application),
            Status::RendicontazioneFinale => $this->blockersForFinalReport($application),
            Status::Erogata => $this->blockersForDisbursement($application),
            default => [],
        };
    }

    /**
     * Dichiarare presentata una domanda a cui mancano documenti obbligatori
     * significa perdere la traccia di cosa resta da fare: da quel momento
     * nessuno li chiederà più.
     *
     * @return array<int, string>
     */
    private function blockersForSubmission(GrantApplication $application): array
    {
        $blockers = [];

        $missing = $this->missingMandatoryDocuments($application, GrantPhase::Application);

        if ($missing !== []) {
            $blockers[] = 'Mancano documenti obbligatori della fase Domanda: '
                .implode(', ', $missing).'.';
        }

        /*
         * Senza mandato firmato la pratica non si presenta.
         *
         * Scelta del committente, e la ragione e' che senza mandato non c'e'
         * nessun accordo scritto su quanto si fattura: il lavoro si fa
         * comunque e la discussione sul compenso arriva dopo, quando
         * l'agevolazione e' gia' concessa e la posizione di chi la chiede e'
         * la piu' debole possibile.
         *
         * Dietro un interruttore perche' le pratiche gia' in corso non hanno
         * un mandato in piattaforma: accenderlo su un archivio esistente le
         * bloccherebbe tutte in una volta.
         */
        if ((bool) config('fianca.mandates.required_to_submit', false)) {
            if (app(MandateService::class)->coveringMandate($application) === null) {
                $blockers[] = 'Manca un mandato firmato e valido che copra questo bando: '
                    .'senza, non ci sono condizioni economiche concordate per iscritto.';
            }
        }

        if ($application->requested_aid_amount === null && $application->planned_investment_amount === null) {
            $blockers[] = 'Indica almeno l\'investimento previsto o l\'agevolazione richiesta.';
        }

        return $blockers;
    }

    /**
     * @return array<int, string>
     */
    private function blockersForApproval(GrantApplication $application): array
    {
        $blockers = [];

        if ($application->granted_at === null) {
            $blockers[] = 'Indica la data di concessione: da quella decorrono le scadenze del bando.';
        }

        if ($application->granted_aid_amount === null) {
            $blockers[] = 'Indica l\'agevolazione concessa.';
        }

        return $blockers;
    }

    /**
     * @return array<int, string>
     */
    private function blockersForExecution(GrantApplication $application): array
    {
        if ($application->investment_start_date === null && $application->granted_at === null) {
            return ['Indica la data di inizio investimento o quella di concessione.'];
        }

        return [];
    }

    /**
     * @return array<int, string>
     */
    private function blockersForFinalReport(GrantApplication $application): array
    {
        $blockers = [];

        // A fase chiusa i documenti non sono ancora stati chiesti: senza questo
        // controllo la pratica passerebbe come se non mancasse niente.
        if (! $this->phases->isOpen($application, GrantPhase::FinalReport)
            && $application->program?->requirementsForPhase(GrantPhase::FinalReport)->isNotEmpty()) {
            $blockers[] = 'Apri prima la fase «Rendicontazione finale» nella sezione Documenti: '
                .'il bando chiede dei documenti che il cliente non ha ancora visto.';
        }

        $missing = $this->missingMandatoryDocuments($application, GrantPhase::FinalReport);

        if ($missing !== []) {
            $blockers[] = 'Mancano documenti obbligatori della rendicontazione finale: '
                .implode(', ', $missing).'.';
        }

        /*
         * Le regole BLOCCANTI del bando fermano qui, e solo qui.
         *
         * Non alla registrazione di una spesa: una spesa si registra sempre,
         * anche se sfora, perche' nasconderla renderebbe la bussola inutile
         * proprio quando serve. E non alla presentazione della domanda: in
         * quel momento il piano e' un'ipotesi e le spese non esistono ancora.
         *
         * E' alla rendicontazione finale che una quota minima violata diventa
         * un importo non ammissibile: fermarsi prima di inviare e' l'ultimo
         * momento utile per rimediare.
         */
        foreach ($this->compass->blockingViolations($application) as $violation) {
            $blockers[] = $violation;
        }

        return $blockers;
    }

    /**
     * @return array<int, string>
     */
    private function blockersForDisbursement(GrantApplication $application): array
    {
        if ($application->disbursed_aid_amount === null) {
            return ['Indica l\'importo erogato dall\'ente.'];
        }

        return [];
    }

    /**
     * Nomi dei documenti obbligatori non ancora verificati per una fase.
     *
     * @return array<int, string>
     */
    private function missingMandatoryDocuments(GrantApplication $application, GrantPhase $phase): array
    {
        return $application->documents()
            ->required()
            ->where('phase', $phase->value)
            ->where('is_mandatory', true)
            ->get()
            ->filter(fn ($document): bool => ! $document->isSatisfied())
            ->map(fn ($document): string => $document->displayTitle())
            ->values()
            ->all();
    }

    /**
     * Spese e documenti che mancano prima di rendicontare o chiudere.
     *
     * @return list<string>
     */
    public function missingBefore(GrantApplication $application, Status $to): array
    {
        return in_array($to, [Status::RendicontazioneFinale, Status::Chiusa], true) ? $this->closing->missing($application) : [];
    }

    /**
     * Transizioni proponibili all'operatore, con l'indicazione di cosa manca.
     *
     * L'interfaccia mostra anche le transizioni bloccate, con il motivo: un
     * pulsante che non appare lascia l'operatore a chiedersi perché.
     *
     * @return array<int, array<string, mixed>>
     */
    public function availableTransitions(GrantApplication $application): array
    {
        $options = [];

        foreach ($this->allowedFrom($application->status) as $target) {
            $blockers = $this->blockers($application, $target);

            $options[] = [
                'status' => $target->value,
                'label' => $target->label(),
                'client_label' => $target->clientLabel(),

                // Il testo dell'avviso che partirà, o null se il cliente non viene avvisato.
                'client_text' => $target->isClientFacingMilestone() ? $target->clientDescription() : null,
                'allowed' => $blockers === [],
                'blockers' => $blockers,

                // Non fermano, ma si leggono prima di confermare.
                'missing' => $this->missingBefore($application, $target),

                // Data, importo e provvedimento si scrivono nel passaggio.
                'needs_grant' => $target === Status::Ammessa,
            ];
        }

        return $options;
    }
}
