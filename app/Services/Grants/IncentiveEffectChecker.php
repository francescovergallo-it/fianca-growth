<?php

namespace App\Services\Grants;

use App\Models\GrantApplication;
use App\Models\Procurement;
use App\Models\ProcurementDocument;
use Illuminate\Support\Carbon;

/**
 * Effetto incentivazione: gli impegni di spesa non prima della domanda.
 *
 * La regola, e l'unica eccezione
 * ------------------------------
 * Il **preventivo** può essere datato prima della domanda: è un'offerta, non un
 * impegno. Tutto il resto — **accettazione del preventivo**, conferma
 * d'ordine, contratto, fatture, DDT, pagamenti — deve venire **dopo**: se è
 * datato prima, l'impegno di spesa risulta assunto prima della domanda e
 * l'agevolazione si perde.
 *
 * Perché è un controllo e non un calcolo
 * --------------------------------------
 * Il verdetto lo dà una persona. Una data anteriore può avere una
 * spiegazione — il documento è stato ridatato, il preventivo è stato
 * controfirmato due volte, la fattura è un acconto su un ordine successivo — e
 * bloccare automaticamente la pratica su un sospetto fermerebbe lavoro
 * legittimo. Ma **tacere** lascerebbe presentare una domanda che l'ente
 * respinge.
 *
 * Quindi: avviso bloccante sul passaggio a «completo», con il documento
 * indicato, finché una persona non registra un esito. Il procurement non si
 * chiude da sé su un dubbio.
 *
 * Le date dell'AI
 * ---------------
 * Una data estratta da un modello **non vale** in questo controllo finché una
 * persona non l'ha confermata: un controllo normativo deciso su un dato letto
 * da un'immagine è un controllo che non esiste.
 */
class IncentiveEffectChecker
{
    /**
     * Controlla le date dei documenti di un acquisto.
     *
     * @return array<string, mixed>
     */
    public function check(Procurement $acquisto): array
    {
        $pratica = $acquisto->application;

        $riferimento = $this->referenceDate($pratica);

        if ($riferimento === null) {
            /*
             * Senza la data della domanda non si controlla niente, e lo si
             * dice.
             *
             * Rispondere «nessun problema» su un controllo che non è stato
             * fatto è il modo più rapido per far credere verificata una
             * pratica che non lo è.
             */
            return [
                'checked' => false,
                'reference_date' => null,
                'problems' => [],
                'message' => 'La data di presentazione della domanda non è registrata: '
                    .'il controllo dell\'effetto incentivazione non è stato fatto. '
                    .'Non vuol dire che sia a posto.',
                'blocks_completion' => false,
            ];
        }

        $problemi = [];

        /** @var ProcurementDocument $riga */
        foreach ($acquisto->documents()->with('document')->get() as $riga) {
            $esito = $this->checkDocument($riga, $riferimento);

            if ($esito !== null) {
                $problemi[] = $esito;
            }
        }

        return [
            'checked' => true,
            'reference_date' => $riferimento->toDateString(),
            'problems' => $problemi,
            'message' => $problemi === []
                ? sprintf(
                    'Tutte le date dei documenti sono successive alla domanda del %s.',
                    $riferimento->format('d/m/Y')
                )
                : sprintf(
                    'Possibile perdita dell\'effetto incentivazione: %d document%s con data '
                    .'anteriore alla domanda del %s, o senza data. Va verificato.',
                    count($problemi),
                    count($problemi) === 1 ? 'o' : 'i',
                    $riferimento->format('d/m/Y')
                ),

            /*
             * Blocca il passaggio a «completo», non la pratica.
             *
             * La differenza conta: la domanda si può ancora presentare, ma il
             * dossier non si dichiara chiuso finché qualcuno non ha guardato
             * quelle date.
             */
            'blocks_completion' => $problemi !== [],
        ];
    }

    /**
     * La data di riferimento: la presentazione della domanda.
     *
     * [CHIEDERE] Il brief prevede che l'evento di riferimento sia
     * configurabile per bando (presentazione della domanda, o altro). Finché
     * la decisione non c'è, si usa la presentazione — che è il caso di tutti i
     * bandi citati nella riunione — e non si inventa una configurazione vuota
     * con l'aria di una funzione.
     */
    public function referenceDate(?GrantApplication $pratica): ?Carbon
    {
        if ($pratica === null) {
            return null;
        }

        return $pratica->submitted_at;
    }

    /**
     * Il problema su un singolo documento, se c'è.
     *
     * @return array<string, mixed>|null
     */
    private function checkDocument(ProcurementDocument $riga, Carbon $riferimento): ?array
    {
        $ruolo = $riga->role;

        if (! $ruolo->mustFollowApplication()) {
            return null;
        }

        $documento = $riga->document;

        if ($documento === null) {
            return null;
        }

        $data = $documento->document_date;

        if ($data === null) {
            /*
             * Una data mancante è un problema, non un'assenza di problema.
             *
             * Senza data non si può dire che il documento sia successivo alla
             * domanda: trattarla come «va bene» sposterebbe il rischio
             * sull'operatore che non ha compilato un campo.
             */
            return [
                'procurement_document_id' => $riga->id,
                'client_document_id' => $documento->id,
                'role' => $ruolo->value,
                'role_label' => $ruolo->label(),
                'title' => $documento->title,
                'document_date' => null,
                'issue' => 'data_mancante',
                'message' => sprintf(
                    '«%s» (%s) non ha una data: non si può verificare che sia successivo '
                    .'alla domanda.',
                    $documento->title,
                    $ruolo->label()
                ),
            ];
        }

        if ($data->greaterThanOrEqualTo($riferimento)) {
            return null;
        }

        return [
            'procurement_document_id' => $riga->id,
            'client_document_id' => $documento->id,
            'role' => $ruolo->value,
            'role_label' => $ruolo->label(),
            'title' => $documento->title,
            'document_date' => $data->toDateString(),
            'issue' => 'data_anteriore',
            'message' => sprintf(
                '«%s» (%s) è datato %s, prima della domanda del %s: l\'impegno di spesa '
                .'risulterebbe assunto prima della domanda.',
                $documento->title,
                $ruolo->label(),
                $data->format('d/m/Y'),
                $riferimento->format('d/m/Y')
            ),
        ];
    }

    /**
     * Il preventivo può essere anteriore: la risposta a chi se lo chiede.
     *
     * Esiste come metodo perché è la domanda che arriva ogni volta, e la
     * risposta è una riga di norma: il preventivo è un'offerta del fornitore,
     * non un impegno dell'impresa.
     */
    public function quoteMayPrecedeApplication(): bool
    {
        return true;
    }
}
