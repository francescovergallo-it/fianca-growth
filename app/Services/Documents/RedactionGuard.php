<?php

namespace App\Services\Documents;

/**
 * Il controllo sull'estratto conto oscurato.
 *
 * Il guasto da intercettare
 * -------------------------
 * Oscurare un PDF **disegnandoci sopra dei rettangoli neri** non nasconde
 * niente: il testo resta sotto, si seleziona, si copia, e si ritrova con
 * qualunque estrattore. È il modo in cui i documenti «oscurati» finiscono per
 * pubblicare esattamente quello che volevano coprire — e chi li ha preparati è
 * convinto del contrario, perché a schermo i rettangoli si vedono.
 *
 * L'unico oscuramento che tiene è **rasterizzare**: la pagina diventa
 * un'immagine, e sotto l'immagine non c'è niente.
 *
 * Che cosa verifica questa classe, e che cosa no
 * ----------------------------------------------
 * Verifica **strutturalmente** che il PDF non abbia un livello di testo: un
 * PDF di sole immagini non dichiara nessun font, perché non ha caratteri da
 * disegnare. La presenza di una risorsa `/Font` significa che qualche testo
 * c'è — e se il documento doveva essere rasterizzato, non lo è.
 *
 * NON è un'estrazione del testo e non dice *quale* testo ci sia: dice che un
 * livello di testo esiste. Per il controllo che serve qui è sufficiente, ed è
 * l'informazione che si può ottenere senza dipendere da un parser PDF.
 *
 * Il verso dell'errore
 * --------------------
 * Un falso allarme (un PDF rasterizzato scartato per una stringa `/Font` in un
 * punto innocuo) costa un caricamento rifatto. Un silenzio costa i movimenti
 * bancari di un cliente in mano a chi legge la pratica. Per questo il controllo
 * è **prudente**: in dubbio rifiuta.
 */
class RedactionGuard
{
    /**
     * Il PDF ha un livello di testo?
     *
     * Restituisce null quando non si può dire — file non leggibile, non un
     * PDF, cifrato. `null` non è `false`: chi chiama deve trattarlo come «non
     * verificato», non come «a posto».
     */
    public function hasTextLayer(string $percorso): ?bool
    {
        if (! is_file($percorso) || ! is_readable($percorso)) {
            return null;
        }

        $contenuto = file_get_contents($percorso);

        if ($contenuto === false || $contenuto === '') {
            return null;
        }

        // Non è un PDF: non si può dire niente sul suo livello di testo.
        if (! str_starts_with($contenuto, '%PDF-')) {
            return null;
        }

        /*
         * Un PDF cifrato non si può ispezionare.
         *
         * Dire «non ha testo» su un file che non si riesce a leggere sarebbe
         * la risposta peggiore possibile.
         */
        if (str_contains($contenuto, '/Encrypt')) {
            return null;
        }

        /*
         * `/Font` è il segnale.
         *
         * Un PDF di sole immagini non dichiara font, perché non ha caratteri
         * da disegnare. La presenza di una risorsa font significa che il
         * documento contiene testo - selezionabile, copiabile, estraibile.
         */
        return str_contains($contenuto, '/Font');
    }

    /**
     * L'estratto conto è stato davvero oscurato?
     *
     * @return array<string, mixed>
     */
    public function inspect(string $percorso): array
    {
        $haTesto = $this->hasTextLayer($percorso);

        if ($haTesto === null) {
            return [
                'checked' => false,
                'rasterised' => null,
                'message' => 'Non si è potuto verificare se il documento è stato rasterizzato: '
                    .'il file non è un PDF leggibile, oppure è protetto. Un estratto conto va '
                    .'caricato come PDF non protetto, oscurato e rasterizzato.',
            ];
        }

        if ($haTesto) {
            return [
                'checked' => true,
                'rasterised' => false,
                'message' => 'Questo PDF contiene ancora un livello di TESTO: i movimenti '
                    .'coperti con rettangoli neri si possono selezionare e copiare. Va '
                    .'oscurato con lo strumento della piattaforma, che rasterizza le pagine, '
                    .'oppure stampato in immagine prima di caricarlo.',
            ];
        }

        return [
            'checked' => true,
            'rasterised' => true,
            'message' => null,
        ];
    }

    /**
     * Si può accettare come estratto conto oscurato?
     *
     * `false` anche quando il controllo non è stato possibile: in dubbio si
     * rifiuta, perché un silenzio costa i movimenti bancari di un cliente in
     * mano a chi legge la pratica, e un falso allarme costa un caricamento
     * rifatto.
     */
    public function isAcceptable(string $percorso): bool
    {
        return $this->inspect($percorso)['rasterised'] === true;
    }
}
