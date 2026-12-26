<?php

namespace App\Enums;

/**
 * Ciclo di vita della pratica.
 *
 * Ogni stato ha DUE testi: uno per lo staff e uno per il cliente. Non è
 * cortesia: «in istruttoria» non dice niente a un imprenditore, e un cliente
 * che non capisce in che punto si trova telefona allo studio.
 *
 * Le transizioni ammesse NON stanno qui: stanno in
 * GrantApplicationStateMachine, che è anche il posto dove vivono le
 * precondizioni (per presentare servono i documenti obbligatori).
 */
enum GrantApplicationStatus: string
{
    case Richiesta = 'richiesta';
    case ValutazionePreliminare = 'valutazione_preliminare';
    case InPreparazione = 'in_preparazione';
    case Presentata = 'presentata';
    case InIstruttoria = 'in_istruttoria';
    case Ammessa = 'ammessa';
    case NonAmmessa = 'non_ammessa';
    case InRealizzazione = 'in_realizzazione';
    case SalInCorso = 'sal_in_corso';
    case RendicontazioneFinale = 'rendicontazione_finale';
    case Erogata = 'erogata';
    case Chiusa = 'chiusa';
    case Archiviata = 'archiviata';
    case Rinunciata = 'rinunciata';

    /**
     * Etichetta per lo staff.
     */
    public function label(): string
    {
        return match ($this) {
            self::Richiesta => 'Richiesta',
            self::ValutazionePreliminare => 'Valutazione preliminare',
            self::InPreparazione => 'In preparazione',
            self::Presentata => 'Presentata',
            self::InIstruttoria => 'In istruttoria',
            self::Ammessa => 'Ammessa',
            self::NonAmmessa => 'Non ammessa',
            self::InRealizzazione => 'In realizzazione',
            self::SalInCorso => 'SAL in corso',
            self::RendicontazioneFinale => 'Rendicontazione finale',
            self::Erogata => 'Erogata',
            self::Chiusa => 'Chiusa',
            self::Archiviata => 'Archiviata',
            self::Rinunciata => 'Rinunciata',
        };
    }

    /**
     * Etichetta per il cliente: breve, senza gergo.
     */
    public function clientLabel(): string
    {
        return match ($this) {
            self::Richiesta => 'Richiesta ricevuta',
            self::ValutazionePreliminare => 'In valutazione',
            self::InPreparazione => 'Stiamo preparando la domanda',
            self::Presentata => 'Domanda inviata',
            self::InIstruttoria => 'In esame dall\'ente',
            self::Ammessa => 'Domanda approvata',
            self::NonAmmessa => 'Domanda non approvata',
            self::InRealizzazione => 'Lavori in corso',
            self::SalInCorso => 'Avanzamento dei lavori',
            self::RendicontazioneFinale => 'Chiusura in corso',
            self::Erogata => 'Contributo erogato',
            self::Chiusa => 'Pratica chiusa',
            self::Archiviata => 'Pratica archiviata',
            self::Rinunciata => 'Pratica ritirata',
        };
    }

    /**
     * Spiegazione per il cliente di cosa sta accadendo e cosa aspettarsi.
     */
    public function clientDescription(): string
    {
        return match ($this) {
            self::Richiesta => 'Abbiamo registrato il vostro interesse. Vi contattiamo noi per i prossimi passi.',
            self::ValutazionePreliminare => 'Stiamo verificando se la vostra azienda rientra nei requisiti del bando.',
            self::InPreparazione => 'Stiamo preparando la documentazione. In questa fase potremmo chiedervi alcuni documenti.',
            self::Presentata => 'Abbiamo inviato la domanda all\'ente. Ora attendiamo la valutazione.',
            self::InIstruttoria => 'L\'ente sta esaminando la domanda. I tempi dipendono da loro: vi aggiorniamo appena sappiamo qualcosa.',
            self::Ammessa => 'La domanda è stata approvata. Si può procedere con gli investimenti previsti.',
            self::NonAmmessa => 'L\'ente non ha approvato la domanda. Vi spieghiamo le ragioni e le alternative possibili.',
            self::InRealizzazione => 'Gli investimenti sono in corso. Mano a mano che arrivano le fatture, caricatele qui.',
            self::SalInCorso => 'Stiamo raccogliendo i documenti dei lavori già fatti, per chiedere una parte del contributo.',
            self::RendicontazioneFinale => 'Stiamo preparando la rendicontazione finale per incassare il saldo.',
            self::Erogata => 'L\'ente ha erogato il contributo.',
            self::Chiusa => 'La pratica è conclusa. I documenti restano consultabili qui.',
            self::Archiviata => 'La pratica è stata archiviata: non ci sono altri passaggi.',
            self::Rinunciata => 'La pratica è stata ritirata.',
        };
    }

    /**
     * Fase del bando corrispondente a questo stato.
     *
     * Serve a sapere quali documenti chiedere: lo stato della pratica e la
     * fase dei documenti sono cose distinte, e il raccordo sta qui.
     */
    public function documentPhase(): ?GrantPhase
    {
        return match ($this) {
            self::Richiesta, self::ValutazionePreliminare, self::InPreparazione => GrantPhase::Application,
            self::SalInCorso => GrantPhase::InterimReport,
            self::RendicontazioneFinale => GrantPhase::FinalReport,
            default => null,
        };
    }

    /**
     * Stati in cui la pratica è ancora viva e richiede attenzione.
     *
     * @return array<int, self>
     */
    public static function open(): array
    {
        return [
            self::Richiesta,
            self::ValutazionePreliminare,
            self::InPreparazione,
            self::Presentata,
            self::InIstruttoria,
            self::Ammessa,
            self::InRealizzazione,
            self::SalInCorso,
            self::RendicontazioneFinale,
        ];
    }

    /**
     * Gli stati in cui si registra una pratica già avviata altrove.
     *
     * @return array<int, self>
     */
    public static function registrable(): array
    {
        return [
            self::InPreparazione,
            self::Presentata,
            self::InIstruttoria,
            self::Ammessa,
            self::InRealizzazione,
            self::SalInCorso,
            self::RendicontazioneFinale,
        ];
    }

    /**
     * Stati terminali: la pratica non si muove più da sola.
     *
     * @return array<int, self>
     */
    public static function terminal(): array
    {
        return [self::Chiusa, self::Archiviata, self::Rinunciata, self::NonAmmessa];
    }

    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, self::terminal(), true);
    }

    /**
     * Vero dal momento in cui l'ente ha concesso: da qui in poi le spese
     * contano e la bussola serve davvero.
     */
    public function isGranted(): bool
    {
        return in_array($this->value, self::grantedValues(), true);
    }

    /**
     * Gli stessi stati, per le query.
     *
     * @return array<int, string>
     */
    public static function grantedValues(): array
    {
        return array_map(fn (self $status): string => $status->value, [
            self::Ammessa,
            self::InRealizzazione,
            self::SalInCorso,
            self::RendicontazioneFinale,
            self::Erogata,
            self::Chiusa,
        ]);
    }

    /**
     * Lo stato merita una notifica al cliente?
     *
     * Solo i passaggi che il cliente riconosce come fatti della **sua**
     * vicenda: la domanda è partita, l'ente ha deciso, i soldi sono arrivati.
     *
     * «Valutazione preliminare» e «in preparazione» sono movimento interno
     * dello studio, e notificarli insegnerebbe al cliente a ignorare le
     * notifiche proprio quando una conta. Anche `NonAmmessa` c'è: una brutta
     * notizia che arriva per telefono tre settimane dopo è peggio della
     * notizia.
     */
    public function isClientFacingMilestone(): bool
    {
        return in_array($this, [
            self::Presentata,
            self::Ammessa,
            self::NonAmmessa,
            self::RendicontazioneFinale,
            self::Erogata,
            self::Chiusa,
        ], true);
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::Richiesta, self::ValutazionePreliminare => 'bg-gray-100 text-gray-700 ring-gray-200',
            self::InPreparazione => 'bg-sky-50 text-sky-700 ring-sky-200',
            self::Presentata, self::InIstruttoria => 'bg-indigo-50 text-indigo-700 ring-indigo-200',
            self::Ammessa, self::InRealizzazione, self::SalInCorso,
            self::RendicontazioneFinale => 'bg-amber-50 text-amber-800 ring-amber-200',
            self::Erogata, self::Chiusa => 'bg-emerald-50 text-emerald-700 ring-emerald-200',
            self::NonAmmessa, self::Rinunciata => 'bg-rose-50 text-rose-700 ring-rose-200',
            self::Archiviata => 'bg-gray-50 text-gray-500 ring-gray-200',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
