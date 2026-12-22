<?php

namespace Tests\Unit\Services\Clients;

use App\Services\Clients\CompanyProfileFields;
use PHPUnit\Framework\TestCase;

class CompanyProfileFieldsTest extends TestCase
{
    public function test_le_tre_forme_dello_stesso_importo_danno_lo_stesso_valore(): void
    {
        $this->assertSame('10000.00', CompanyProfileFields::amount('10.000,00'));
        $this->assertSame('10000.00', CompanyProfileFields::amount('€ 10.000'));
        $this->assertSame('10000.00', CompanyProfileFields::amount('10000.00'));
    }

    public function test_un_importo_italiano_con_decimali(): void
    {
        $this->assertSame('1234.56', CompanyProfileFields::amount('1.234,56'));
    }

    public function test_una_forma_all_inglese_non_viene_letta_a_caso(): void
    {
        // «1,234.56» non è italiano: prima veniva letto 1,23. Ora resta com'è
        // e lo ferma la validazione, invece di salvare un numero sbagliato.
        $this->assertSame('1,234.56', CompanyProfileFields::amount('1,234.56'));
    }
}
