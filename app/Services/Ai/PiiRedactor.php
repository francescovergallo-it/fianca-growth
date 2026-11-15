<?php

namespace App\Services\Ai;

/**
 * Mascheratura dei dati personali prima dell'invio a un provider AI.
 *
 * Attuazione della baseline §2.1 e §3 (data minimization): quello che non
 * serve al compito non esce dal server. I segnaposto sono reversibili lato
 * server (`[CF_1]`, `[EMAIL_1]`), così la risposta del provider può essere
 * riportata ai valori reali prima di mostrarla all'operatore.
 *
 * Cosa NON viene mascherato, per scelta:
 * - partita IVA (11 cifre) e codice fiscale numerico dell'azienda: servono al
 *   compito e non identificano una persona fisica;
 * - ragione sociale.
 *
 * L'ordine delle sostituzioni conta: i nomi espliciti per primi (altrimenti
 * un indirizzo che contiene un nome lo nasconderebbe), poi email prima dei
 * telefoni (un'email contiene cifre) e IBAN prima dei codici fiscali
 * (entrambi alfanumerici).
 */
class PiiRedactor
{
    /**
     * Codice fiscale di persona fisica: 16 caratteri con struttura fissa.
     * Non intercetta le 11 cifre della partita IVA, che resta in chiaro.
     */
    private const FISCAL_CODE = '/\b[A-Za-z]{6}\d{2}[A-EHLMPR-Ta-ehlmpr-t]\d{2}[A-Za-z]\d{3}[A-Za-z]\b/';

    private const IBAN = '/\b[A-Z]{2}\d{2}[ ]?(?:[A-Z0-9][ ]?){11,30}\b/';

    private const EMAIL = '/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}\b/';

    /**
     * Telefoni italiani: prefisso internazionale facoltativo, fisso o mobile,
     * con separatori comuni.
     *
     * Il lookahead `(?!\d{11}(?!\d))` esclude le sequenze di esattamente 11
     * cifre, cioè le partite IVA: senza di esso "partita IVA 03288020732"
     * verrebbe mascherata come se fosse un numero di telefono, mentre la
     * P.IVA deve restare in chiaro.
     */
    private const PHONE = '/(?<!\w)(?!\d{11}(?!\d))(?:(?:\+|00)39[\s.\-]?)?(?:0\d{1,3}|3\d{2})[\s.\-]?\d{3}[\s.\-]?\d{3,4}\b/';

    /**
     * Indirizzi: via/piazza/corso... seguiti da denominazione e civico.
     */
    private const ADDRESS = '/\b(?:via|viale|v\.le|piazza|p\.zza|piazzale|corso|c\.so|largo|vicolo|strada|contrada|localit[àa]|borgo|lungomare)\s+[A-Za-zÀ-ÿ\'\.\s]{2,60}?\s*,?\s*(?:n\.?\s*)?\d+[A-Za-z]?\b/iu';

    /**
     * Documenti d'identità italiani: carta d'identità, passaporto e patente
     * hanno tutti la forma due lettere + sette cifre (+ eventuale lettera).
     */
    private const DOCUMENT_NUMBER = '/\b(?:C[AI]|A[A-Z]|Y[A-Z])\d{7}[A-Z]?\b/';

    /**
     * Maschera un testo e restituisce anche la mappa per ricostruirlo.
     */
    public function redact(string $text, ?RedactionProfile $profile = null): RedactionResult
    {
        $map = [];
        $counts = [];

        $redacted = $this->apply($text, $profile ?? RedactionProfile::standard(), $map, $counts);

        return new RedactionResult($redacted, $map, $counts);
    }

    /**
     * Scorciatoia per i casi in cui serve solo il testo mascherato.
     */
    public function redactToString(string $text, ?RedactionProfile $profile = null): string
    {
        return $this->redact($text, $profile)->text;
    }

    /**
     * Maschera più testi condividendo la stessa mappa: lo stesso valore
     * riceve lo stesso segnaposto in tutti i pezzi del prompt.
     *
     * @param  array<array-key, string>  $texts
     * @return array{0: array<array-key, string>, 1: RedactionResult}
     */
    public function redactMany(array $texts, ?RedactionProfile $profile = null): array
    {
        $profile ??= RedactionProfile::standard();
        $map = [];
        $counts = [];

        $redacted = [];

        foreach ($texts as $key => $text) {
            $redacted[$key] = $this->apply($text, $profile, $map, $counts);
        }

        return [$redacted, new RedactionResult(implode("\n", $redacted), $map, $counts)];
    }

    /**
     * Unica implementazione: `redact()` e `redactMany()` differiscono solo
     * per il fatto di condividere o no la mappa.
     *
     * @param  array<string, string>  $map
     * @param  array<string, int>  $counts
     */
    private function apply(string $text, RedactionProfile $profile, array &$map, array &$counts): string
    {
        if ($text === '') {
            return $text;
        }

        if ($profile->names !== []) {
            $text = $this->redactNames($text, $profile->names, $map, $counts);
        }

        $rules = [
            [$profile->emails, self::EMAIL, 'EMAIL'],
            [$profile->ibans, self::IBAN, 'IBAN'],
            [$profile->fiscalCodes, self::FISCAL_CODE, 'CF'],
            [$profile->documentNumbers, self::DOCUMENT_NUMBER, 'DOC'],
            [$profile->addresses, self::ADDRESS, 'INDIRIZZO'],
            [$profile->phones, self::PHONE, 'TEL'],
        ];

        foreach ($rules as [$enabled, $pattern, $label]) {
            if ($enabled) {
                $text = $this->replace($text, $pattern, $label, $map, $counts);
            }
        }

        return $text;
    }

    /**
     * @param  array<string, string>  $map
     * @param  array<string, int>  $counts
     */
    private function replace(string $text, string $pattern, string $label, array &$map, array &$counts): string
    {
        return (string) preg_replace_callback(
            $pattern,
            function (array $matches) use ($label, &$map, &$counts): string {
                $original = $matches[0];

                // Lo stesso valore riceve sempre lo stesso segnaposto: il
                // provider capisce che si tratta della stessa persona senza
                // sapere chi sia.
                $existing = array_search($original, $map, true);

                if ($existing !== false) {
                    return (string) $existing;
                }

                $index = ($counts[$label] ?? 0) + 1;
                $counts[$label] = $index;
                $placeholder = '['.$label.'_'.$index.']';
                $map[$placeholder] = $original;

                return $placeholder;
            },
            $text
        );
    }

    /**
     * @param  array<int, string>  $names
     * @param  array<string, string>  $map
     * @param  array<string, int>  $counts
     */
    private function redactNames(string $text, array $names, array &$map, array &$counts): string
    {
        // Dai più lunghi ai più corti: "Mario Rossi Bianchi" prima di
        // "Mario Rossi", altrimenti resterebbe un frammento scoperto.
        $names = array_values(array_unique(array_filter(array_map('trim', $names))));
        usort($names, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        foreach ($names as $name) {
            // Sotto i tre caratteri il rischio di falsi positivi è troppo alto.
            if (mb_strlen($name) < 3) {
                continue;
            }

            $text = $this->replace($text, '/\b'.preg_quote($name, '/').'\b/iu', 'NOME', $map, $counts);
        }

        return $text;
    }
}
