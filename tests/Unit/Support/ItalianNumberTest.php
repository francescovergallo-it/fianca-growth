<?php

namespace Tests\Unit\Support;

use App\Support\ItalianNumber;
use PHPUnit\Framework\TestCase;

class ItalianNumberTest extends TestCase
{
    public function test_il_decimale_all_italiana_usa_la_virgola(): void
    {
        $this->assertSame('1.8', ItalianNumber::toDecimalString('1,8'));
        $this->assertSame('180000.50', ItalianNumber::toDecimalString('180.000,50'));
    }

    public function test_il_punto_da_solo_a_gruppi_di_tre_e_migliaia(): void
    {
        // Il caso che non deve sbagliare: 1.800 è milleottocento, non 1,8.
        $this->assertSame('1800', ItalianNumber::toDecimalString('1.800'));
        $this->assertSame('180000', ItalianNumber::toDecimalString('180.000'));
        $this->assertSame('1000000', ItalianNumber::toDecimalString('1.000.000'));
    }

    public function test_il_punto_decimale_all_inglese_resta(): void
    {
        // Senza virgola e non a gruppi di tre: è un decimale, il punto resta.
        $this->assertSame('180000.50', ItalianNumber::toDecimalString('180000.50'));
        $this->assertSame('12.5', ItalianNumber::toDecimalString('12.5'));
    }

    public function test_con_entrambi_i_separatori_solo_la_forma_italiana(): void
    {
        $this->assertSame('1800.5', ItalianNumber::toDecimalString('1.800,5'));

        // Forma all'inglese: lasciata com'è, la boccerà `numeric` invece di
        // diventare 1,23456.
        $this->assertSame('1,234.56', ItalianNumber::toDecimalString('1,234.56'));
    }

    public function test_un_gruppo_con_zero_iniziale_non_e_migliaia(): void
    {
        // «0.500» è zero virgola cinque, non cinquecento.
        $this->assertSame('0.500', ItalianNumber::toDecimalString('0.500'));
    }

    public function test_un_valore_non_scalare_passa_oltre_intatto(): void
    {
        // Un array da un campo manomesso: non diventa un numero, lo boccia
        // la convalida.
        $this->assertSame(['x'], ItalianNumber::toDecimalString(['x']));
    }

    public function test_gli_interi_e_gli_spazi_e_l_euro(): void
    {
        $this->assertSame('180000', ItalianNumber::toDecimalString('180000'));
        $this->assertSame('1800', ItalianNumber::toDecimalString('  1.800 € '));
    }

    public function test_il_vuoto_torna_null(): void
    {
        $this->assertNull(ItalianNumber::toDecimalString(null));
        $this->assertNull(ItalianNumber::toDecimalString('   '));
    }

    public function test_i_numeri_veri_passano_intatti(): void
    {
        $this->assertSame('1800', ItalianNumber::toDecimalString(1800));
        $this->assertSame('1.8', ItalianNumber::toDecimalString(1.8));
    }

    public function test_gli_importi_negativi_tengono_il_segno(): void
    {
        $this->assertSame('-1800', ItalianNumber::toDecimalString('-1.800'));
        $this->assertSame('-1000.50', ItalianNumber::toDecimalString('-1.000,50'));
        $this->assertSame('-5000.50', ItalianNumber::toDecimalString('-5000,50'));
        // Un «-» da solo non è un numero: resta com'è e lo boccia `numeric`.
        $this->assertSame('-', ItalianNumber::toDecimalString('-'));
        // Il meno tipografico «−» (U+2212) vale come il meno normale.
        $this->assertSame('-1800.25', ItalianNumber::toDecimalString("\u{2212}1.800,25"));
        // Un solo segno: un secondo segno resta com'è e lo boccia `numeric`.
        $this->assertSame('+-5', ItalianNumber::toDecimalString('+-5'));
        $this->assertSame('--5', ItalianNumber::toDecimalString('--5'));
        $this->assertSame('5', ItalianNumber::toDecimalString('+5'));
    }
}
