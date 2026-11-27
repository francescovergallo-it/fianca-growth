<?php

namespace App\Services\ClientArea;

use App\Enums\ExpenseStatus;
use App\Enums\ProcurementStatus;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GrantApplication;
use App\Models\GrantApplicationTechnicalRequirement;
use App\Models\IntegrationRequest;
use App\Models\IntegrationRequestItem;
use App\Models\Procurement;
use App\Services\Grants\PaymentProofService;
use App\Services\Grants\ProcurementService;
use Illuminate\Support\Carbon;

/**
 * La rendicontazione vista dall'impresa.
 *
 * Lo studio guarda checklist, stati e scostamenti; l'impresa ha bisogno di
 * sapere **che cosa deve fare lei**. Questa classe traduce: dalla checklist
 * del ciclo documentale alle frasi «Manca la contabile del bonifico eseguito
 * per la fattura n. 12», dagli elementi d'integrazione a quelli che deve
 * fornire l'impresa, dai titoli tecnici a quelli confermati.
 *
 * Tre regole, ognuna con il suo motivo:
 *
 * - **allowlist dei campi**: ogni chiave è scritta qui. Un campo aggiunto
 *   domani al servizio interno non arriva al cliente finché qualcuno non lo
 *   nomina. Note interne, confidenze, controlli sull'effetto incentivazione e
 *   nomi del personale non escono;
 * - **solo quello che l'impresa può fare**: il controllo delle date
 *   dell'effetto incentivazione è un lavoro dello studio, e mostrarlo al
 *   cliente come «mancante» lo manderebbe a cercare un documento che non
 *   esiste;
 * - **i suggerimenti non escono**: un titolo tecnico suggerito e non
 *   confermato non è un requisito, e dirlo all'impresa le farebbe aprire una
 *   pratica edilizia che forse non serve.
 *
 * Nessun dato di firma o timbro passa di qui: il modulo è bloccato, e non c'è
 * nessuna chiave che lo nomini.
 */
class ClientReportingView
{
    /**
     * I passi della checklist che l'impresa può risolvere da sé.
     *
     * `effetto_incentivazione` resta fuori di proposito: è una verifica sulle
     * date, e la fa lo studio.
     *
     * @var array<int, string>
     */
    private const PASSI_DEL_CLIENTE = [
        'avvio', 'fatture', 'consegna', 'pagamento', 'estratto_conto', 'liberatoria', 'piano_rate',
        'perizia_giurata',
    ];

    public function __construct(
        private readonly ProcurementService $procurements,
        private readonly PaymentProofService $payments,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forApplication(GrantApplication $pratica): array
    {
        return [
            'procurements' => $this->acquisti($pratica),
            'payment_reminders' => $this->promemoriaPagamenti($pratica),
            'integrations' => $this->integrazioni($pratica),
            'technical' => $this->titoli($pratica),
        ];
    }

    // ------------------------------------------------------------------
    // Acquisti
    // ------------------------------------------------------------------

    /**
     * @return array<int, array<string, mixed>>
     */
    private function acquisti(GrantApplication $pratica): array
    {
        return Procurement::query()
            ->where('grant_application_id', $pratica->id)
            ->with(['expenses.payments', 'documents', 'application.program'])
            ->orderBy('id')
            ->get()
            ->map(function (Procurement $acquisto): array {
                $this->procurements->refreshStatus($acquisto);

                $daFare = $this->daFare($acquisto);

                return [
                    'id' => $acquisto->id,
                    'description' => $acquisto->description,
                    'status_label' => $this->statoPerIlCliente($acquisto->status),
                    'is_complete' => $acquisto->status->isReportable(),
                    'to_do' => $daFare,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Le frasi «che cosa manca», in linguaggio semplice.
     *
     * @return array<int, string>
     */
    private function daFare(Procurement $acquisto): array
    {
        $frasi = [];

        foreach ($this->procurements->checklist($acquisto) as $passo) {
            if (! in_array($passo['key'], self::PASSI_DEL_CLIENTE, true)) {
                continue;
            }

            if (! in_array($passo['status'], ['mancante', 'da_verificare'], true)) {
                continue;
            }

            /*
             * Il pagamento si dice FATTURA PER FATTURA.
             *
             * «Manca un pagamento» manda l'impresa a ricontrollare tutto;
             * «manca la contabile della fattura n. 12» le dice quale foglio
             * cercare.
             */
            /*
             * La perizia «da verificare» è lavoro dello studio.
             *
             * Vuol dire che il gruppo non è ricostruito e non si sa se il
             * fornitore è collegato: chiedere all'impresa una perizia per un
             * dubbio dello studio le farebbe pagare un perito forse per niente.
             */
            if ($passo['key'] === 'perizia_giurata' && $passo['status'] === 'da_verificare') {
                continue;
            }

            if ($passo['key'] === 'pagamento') {
                array_push($frasi, ...$this->pagamentiMancanti($acquisto));

                continue;
            }

            $frase = match ($passo['key']) {
                'avvio' => 'Manca il documento che avvia la spesa: il contratto, il preventivo '
                    .'accettato e firmato, oppure la conferma d\'ordine.',
                'fatture' => $passo['status'] === 'mancante'
                    ? 'Manca la fattura del fornitore.'
                    : 'Manca ancora qualche fattura: l\'importo fatturato non arriva a quello '
                        .'del contratto.',
                'consegna' => 'Manca la prova della consegna: il DDT (documento di trasporto) '
                    .'oppure la fattura accompagnatoria.',
                'estratto_conto' => 'Manca l\'estratto conto della banca con il movimento del '
                    .'pagamento. Gli altri movimenti vanno oscurati prima di caricarlo.',

                /*
                 * La liberatoria si chiede come consiglio, quando è facoltativa.
                 *
                 * Presentarla come obbligatoria su un bando che non la pretende
                 * farebbe telefonare il cliente al fornitore per niente; tacerla
                 * gli farebbe perdere una prova utile.
                 */
                'liberatoria' => ($passo['optional'] ?? false)
                    ? 'Consigliata: la dichiarazione liberatoria del fornitore, che conferma di '
                        .'essere stato pagato.'
                    : 'Manca la dichiarazione liberatoria del fornitore.',
                'piano_rate' => 'Manca il piano dei canoni del contratto di leasing.',
                'perizia_giurata' => 'Serve una perizia giurata sul valore della fornitura: il '
                    .'fornitore risulta un\'impresa del vostro gruppo.',
            };

            $frasi[] = $frase;
        }

        return $frasi;
    }

    /**
     * @return array<int, string>
     */
    private function pagamentiMancanti(Procurement $acquisto): array
    {
        $fatture = $acquisto->expenses
            ->filter(fn (Expense $f): bool => $f->status !== ExpenseStatus::Scartata);

        if ($fatture->isEmpty()) {
            // Senza fattura non c'è niente da pagare: la frase sulla fattura
            // mancante l'ha già detto.
            return [];
        }

        $frasi = [];

        foreach ($fatture as $fattura) {
            $saldo = $this->payments->invoiceBalance($fattura);

            if ($saldo['fully_paid']) {
                continue;
            }

            $numero = $fattura->invoice_number ?: 'senza numero';

            $senzaCro = $fattura->payments->first(
                fn (ExpensePayment $p): bool => $p->verification_status === ExpensePayment::VERIFICATION_PENDING
                    && ! $p->hasExecutionReference()
            );

            $respinto = $fattura->payments->first(
                fn (ExpensePayment $p): bool => $p->verification_status === ExpensePayment::VERIFICATION_REJECTED
            );

            $frasi[] = match (true) {
                $respinto !== null => sprintf(
                    'Il pagamento della fattura n. %s non è stato accettato: %s',
                    $numero,
                    rtrim((string) $respinto->verification_note, '.').'.'
                ),
                $senzaCro !== null => sprintf(
                    'Per la fattura n. %s manca il numero CRO o TRN del bonifico: si trova '
                    .'sulla contabile del bonifico eseguito, non sulla disposizione.',
                    $numero
                ),
                $saldo['awaiting_verification'] > 0.009 => sprintf(
                    'Il pagamento della fattura n. %s è in verifica da parte dello studio.',
                    $numero
                ),
                $saldo['paid_verified'] > 0.009 => sprintf(
                    'La fattura n. %s risulta pagata solo in parte: restano %s €.',
                    $numero,
                    number_format($saldo['remaining'], 2, ',', '.')
                ),
                default => sprintf(
                    'Manca la contabile del bonifico eseguito per la fattura n. %s.',
                    $numero
                ),
            };
        }

        return $frasi;
    }

    private function statoPerIlCliente(ProcurementStatus $stato): string
    {
        return match ($stato) {
            ProcurementStatus::Aperto => 'Da avviare',
            ProcurementStatus::DocumentazioneInCorso => 'Documenti in arrivo',
            ProcurementStatus::PagamentiParziali => 'Pagato in parte',
            ProcurementStatus::PagatoIntegralmente => 'Pagato, documenti da completare',
            ProcurementStatus::Completo => 'Completo',
            ProcurementStatus::Rendicontato => 'Rendicontato',
        };
    }

    // ------------------------------------------------------------------
    // Promemoria dei pagamenti sospesi
    // ------------------------------------------------------------------

    /**
     * Quanto resta da pagare, e entro quando.
     *
     * Lo stesso calcolo dell'avviso dello studio (residuo da pagare più
     * residuo da fatturare, termine = fine del periodo di realizzazione), così
     * cliente e studio vedono lo stesso numero. Senza termine non si dà: un
     * promemoria «entro il —» non dice niente.
     *
     * @return array<int, array<string, mixed>>
     */
    private function promemoriaPagamenti(GrantApplication $pratica): array
    {
        $termine = $pratica->investment_end_date;

        if ($termine === null) {
            return [];
        }

        $giorni = (int) Carbon::today()->diffInDays($termine, false);

        return Procurement::query()
            ->where('grant_application_id', $pratica->id)
            ->with('expenses.payments')
            ->get()
            ->map(function (Procurement $acquisto) use ($termine, $giorni): ?array {
                $daPagare = $acquisto->remainingToPay();

                if ($daPagare <= 0.009) {
                    return null;
                }

                return [
                    'procurement_id' => $acquisto->id,
                    'description' => $acquisto->description,
                    'remaining_to_pay' => round($daPagare, 2),
                    'deadline' => $termine->toDateString(),
                    'days_left' => $giorni,
                    'is_past' => $giorni < 0,
                    'message' => $giorni < 0
                        ? sprintf(
                            'Il termine per pagare era il %s: chiamateci subito.',
                            $termine->format('d/m/Y')
                        )
                        : sprintf(
                            'Restano %s € da pagare entro il %s (fra %d giorni). Dopo quella data '
                            .'il pagamento non si può più rendicontare.',
                            number_format($daPagare, 2, ',', '.'),
                            $termine->format('d/m/Y'),
                            $giorni
                        ),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    // ------------------------------------------------------------------
    // Integrazioni
    // ------------------------------------------------------------------

    /**
     * Le richieste aperte, con gli elementi che deve fornire l'impresa.
     *
     * Gli elementi a carico dello studio si contano ma non si elencano: il
     * cliente deve sapere che cosa tocca a lui, e una lista con dentro il
     * lavoro dello studio gli farebbe cercare documenti che non deve fornire.
     *
     * @return array<int, array<string, mixed>>
     */
    private function integrazioni(GrantApplication $pratica): array
    {
        return IntegrationRequest::query()
            ->where('grant_application_id', $pratica->id)
            ->with('items')
            ->orderByDesc('received_at')
            ->get()
            ->reject(fn (IntegrationRequest $r): bool => $r->isClosed())
            ->map(function (IntegrationRequest $r): array {
                $delCliente = $r->items->filter(
                    fn (IntegrationRequestItem $i): bool => $i->responsible === IntegrationRequestItem::RESPONSIBLE_COMPANY
                );

                return [
                    'id' => $r->id,
                    'subject' => $r->subject,
                    'received_at' => $r->received_at->toDateString(),
                    'due_date' => $r->due_date?->toDateString(),
                    'is_overdue' => $r->isOverdue(),
                    'items' => $delCliente->map(fn (IntegrationRequestItem $i): array => [
                        'id' => $i->id,
                        'description' => $i->description,
                        'is_done' => $i->status !== IntegrationRequestItem::STATUS_REQUESTED,
                    ])->values()->all(),
                    'studio_items_pending' => $r->items
                        ->reject(fn (IntegrationRequestItem $i): bool => $i->responsible === IntegrationRequestItem::RESPONSIBLE_COMPANY)
                        ->where('status', IntegrationRequestItem::STATUS_REQUESTED)
                        ->count(),
                ];
            })
            ->values()
            ->all();
    }

    // ------------------------------------------------------------------
    // Titoli tecnici
    // ------------------------------------------------------------------

    /**
     * @return array<int, array<string, mixed>>
     */
    private function titoli(GrantApplication $pratica): array
    {
        return GrantApplicationTechnicalRequirement::query()
            ->where('grant_application_id', $pratica->id)
            ->with('type')
            ->get()
            ->reject(fn (GrantApplicationTechnicalRequirement $r): bool => $r->isSuggestion())
            ->map(fn (GrantApplicationTechnicalRequirement $r): array => [
                'id' => $r->id,
                'name' => $r->type?->name,
                'explanation' => $r->type?->explanationForClient(),
                'status_label' => $r->status->label(),
                'is_done' => $r->status->allowsProgress(),
            ])
            ->values()
            ->all();
    }
}
