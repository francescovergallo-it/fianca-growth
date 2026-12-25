<?php

namespace Tests\Unit\Services\Grants;

use App\Services\Grants\Drafts\FigureGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FigureGuardTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function casi(): array
    {
        return [
            'importo della fonte' => ['Costa 120.000 €.', 'Voce: 120.000,00 €', 'Costa 120.000 €.'],
            'scritto a parole' => ['Dotazione di 5 milioni di euro.', 'pari a € 5.000.000', 'Dotazione di 5 milioni di euro.'],
            'tabella senza simbolo' => ['Il massimale è 150.000 euro.', "Massimale (euro)\n150.000", 'Il massimale è 150.000 euro.'],
            'importo inventato' => ['Costa € 130.000.', 'Voce: 120.000 €', 'Costa [DA VERIFICARE: € 130.000].'],
            'percentuale inventata' => ['Copre il 45% e il 4 per cento.', 'il 4% delle spese, art. 45', 'Copre il [DA VERIFICARE: 45%] e il 4 per cento.'],
            'già segnato' => ['[DA COMPLETARE: costo, forse 9 €]', '', '[DA COMPLETARE: costo, forse 9 €]'],
            'una cifra segnata altrove non è una fonte' => ['Vale 900 €.', '[DA VERIFICARE: 900 €]', 'Vale [DA VERIFICARE: 900 €].'],
            'numeri che non sono cifre' => ['Articolo 7, nel 2027, 3 macchine.', '', 'Articolo 7, nel 2027, 3 macchine.'],
            'decimali' => ['Il 2,5% di 1.234,50 euro.', '2.5 % su 1234,50 €', 'Il 2,5% di 1.234,50 euro.'],
        ];
    }

    #[DataProvider('casi')]
    public function test_le_cifre_senza_fonte_si_segnano(string $testo, string $fonti, string $atteso): void
    {
        $this->assertSame($atteso, (new FigureGuard)->mark($testo, $fonti));
    }
}
