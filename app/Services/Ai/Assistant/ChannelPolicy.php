<?php

namespace App\Services\Ai\Assistant;

use App\Enums\AssistantChannel;
use Illuminate\Support\Facades\Log;

/**
 * Cosa può uscire su un canale.
 *
 * Sul canale Telegram gli importi in euro **non escono** (decisione del
 * committente): resta la percentuale, che è l'informazione utile in mobilità,
 * senza il valore che si vorrebbe non avere in una chat che passa per i
 * server di un terzo.
 *
 * La rimozione avviene **sui dati**, prima che il modello li veda. È la
 * differenza fra una regola e una speranza: un filtro sul testo finale si
 * aggira con «sessantamila» invece di «60.000 €», mentre un valore che il
 * modello non ha ricevuto non può scriverlo.
 *
 * Resta comunque un controllo in uscita, perché un modello può *inventare* un
 * importo. Quando scatta, la risposta viene sostituita e il fatto registrato:
 * un'allucinazione su un numero è un problema in sé, non solo una fuga.
 */
class ChannelPolicy
{
    /**
     * Chiavi che contengono un valore in euro e vanno rimosse sempre.
     *
     * Il controllo è sul **nome**, non sul valore: un numero non si distingue
     * da un altro guardandolo.
     */
    private const AMOUNT_KEY_PATTERN = '/(^|_)amounts?$/';

    /**
     * Contenitori i cui valori numerici sono euro.
     *
     * Dentro `spend` le chiavi si chiamano `planned`, `spent`, `remaining`: da
     * sole sono parole generiche — `planned_hours` non è denaro — quindi si
     * guarda il contenitore e non la chiave.
     */
    private const MONEY_CONTAINERS = ['spend', 'amounts', 'expenses', 'invoices', 'costs'];

    /**
     * Rimuove dai risultati degli strumenti ciò che il canale non ammette.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    public function scrub(array $result, AssistantChannel $channel): array
    {
        if (! $channel->hidesAmounts()) {
            return $result;
        }

        return $this->walk($result, null);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function walk(array $data, ?string $parentKey): array
    {
        $pulito = [];

        foreach ($data as $key => $value) {
            if (is_string($key)) {
                /*
                 * Le percentuali passano sempre.
                 *
                 * Sono il motivo per cui il canale è utile: «rendicontato il
                 * 60%» risponde alla domanda vera senza portarsi dietro il
                 * valore.
                 */
                $isPercent = str_ends_with($key, '_percent') || str_ends_with($key, '_percentage');

                if (! $isPercent) {
                    if (preg_match(self::AMOUNT_KEY_PATTERN, $key) === 1) {
                        continue;
                    }

                    if (
                        $parentKey !== null
                        && in_array($parentKey, self::MONEY_CONTAINERS, true)
                        && is_numeric($value)
                    ) {
                        continue;
                    }
                }
            }

            $pulito[$key] = is_array($value)
                ? $this->walk($value, is_string($key) ? $key : $parentKey)
                : $value;
        }

        return $pulito;
    }

    /**
     * Controllo in uscita: la risposta contiene un importo in euro?
     *
     * Dopo la pulizia dei dati non dovrebbe succedere. Se succede, il modello
     * l'ha inventato, e un numero inventato su una pratica è peggio di una
     * risposta mancante: chi lo legge lo prende per buono.
     *
     * Non cerca «un numero grande»: un id di pratica, un anno e un CAP sono
     * numeri. Cerca i segni di una **valuta**.
     */
    public function containsAmount(string $text): bool
    {
        return preg_match('/(€|\bEUR\b|\beuro\b)/iu', $text) === 1;
    }

    /**
     * La risposta, ripulita e accorciata per il canale.
     */
    public function enforce(string $answer, AssistantChannel $channel): string
    {
        if ($channel->hidesAmounts() && $this->containsAmount($answer)) {
            Log::warning('[Assistente] Importo in una risposta su un canale che non li ammette.', [
                'canale' => $channel->value,
            ]);

            return 'La risposta conteneva importi in euro, che su questo canale non escono. '
                .'Apri FIANCA Growth per i valori: qui posso dirti stati, percentuali, '
                .'scadenze e documenti mancanti.';
        }

        $limite = $channel->maxAnswerChars();

        if ($limite !== null && mb_strlen($answer) > $limite) {
            // Si taglia sull'ultimo capoverso intero: una risposta troncata a
            // metà frase sembra un errore del sistema invece di un limite.
            $tagliato = mb_substr($answer, 0, $limite);
            $ultimo = mb_strrpos($tagliato, "\n");

            if ($ultimo !== false && $ultimo > (int) ($limite * 0.5)) {
                $tagliato = mb_substr($tagliato, 0, $ultimo);
            }

            return rtrim($tagliato)."\n\n(…risposta accorciata. Il resto è in FIANCA Growth.)";
        }

        return $answer;
    }
}
