<?php

namespace App\Services\Grants\Drafts;

/**
 * Nessun importo e nessuna percentuale che non venga da una fonte.
 *
 * Al modello si dice di non inventarne, ma non basta dirlo: ogni cifra del
 * testo si ricerca nelle fonti, e quella che non c'è diventa un punto da
 * verificare a mano. Anche un totale giusto calcolato dal modello ci finisce:
 * meglio un controllo in più.
 */
class FigureGuard
{
    private const NUMBER = '\d+(?:\.\d+)*(?:,\d+)?';

    private const SCALE = ['mila' => 1_000, 'milione' => 1_000_000, 'milioni' => 1_000_000, 'miliardo' => 1_000_000_000, 'miliardi' => 1_000_000_000];

    public function mark(string $text, string $sources): string
    {
        $known = $this->known($sources);

        return (string) preg_replace_callback(
            // I punti già segnati si saltano.
            '/\[DA [^\]]*\]|'.$this->pattern().'/iu',
            function (array $match) use ($known): string {
                if (str_starts_with($match[0], '[')) {
                    return $match[0];
                }

                [$kind, $value] = $this->parse($match);

                return isset($known[$kind][$value]) ? $match[0] : '[DA VERIFICARE: '.trim($match[0]).']';
            },
            $text,
        );
    }

    /** @return array{euro: array<string, true>, percento: array<string, true>} */
    private function known(string $sources): array
    {
        $known = ['euro' => [], 'percento' => []];
        // Una cifra da verificare in un'altra sezione non è una fonte.
        $sources = (string) preg_replace('/\[DA [^\]]*\]/u', '', $sources);
        preg_match_all('/'.$this->pattern().'/iu', $sources, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            [$kind, $value] = $this->parse($match);
            $known[$kind][$value] = true;
        }

        // Nelle tabelle dei PDF il simbolo dell'euro sta nell'intestazione.
        preg_match_all('/(?<![\d.,])\d{1,3}(?:\.\d{3})+(?:,\d+)?(?![\d])/', $sources, $plain);

        foreach ($plain[0] as $number) {
            $known['euro'][$this->key($this->number($number))] = true;
        }

        return $known;
    }

    private function pattern(): string
    {
        $scale = implode('|', array_reverse(array_keys(self::SCALE)));

        return '(?:(?:€|\beuro)\s*(?<after>'.self::NUMBER.')(?:\s*(?<scale1>'.$scale.')\b)?'
            .'|(?<![\d.,])(?<before>'.self::NUMBER.')(?:\s*(?<scale2>'.$scale.')\b)?\s*(?:di\s+)?(?<unit>€|euro\b|%|per\s*cento\b))';
    }

    /**
     * @param  array<array-key, string>  $match
     * @return array{0: 'euro'|'percento', 1: string}
     */
    private function parse(array $match): array
    {
        $after = ($match['after'] ?? '') !== '';
        $unit = mb_strtolower($match['unit'] ?? '');
        $scale = self::SCALE[mb_strtolower(($match[$after ? 'scale1' : 'scale2'] ?? '') ?: '-')] ?? 1;

        return [
            ! $after && ($unit === '%' || str_starts_with($unit, 'per')) ? 'percento' : 'euro',
            $this->key($this->number($after ? $match['after'] : ($match['before'] ?? '0')) * $scale),
        ];
    }

    /** «1.234,50» e «1234,5» sono la stessa cifra; «2.5» è due e mezzo. */
    private function number(string $number): float
    {
        $number = rtrim($number, '.');

        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $number) === 1 || str_contains($number, ',')) {
            $number = str_replace('.', '', $number);
        }

        return (float) str_replace(',', '.', $number);
    }

    private function key(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
