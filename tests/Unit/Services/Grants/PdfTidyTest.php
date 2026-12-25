<?php

namespace Tests\Unit\Services\Grants;

use App\Services\Grants\Reading\PdfText;
use PHPUnit\Framework\TestCase;

class PdfTidyTest extends TestCase
{
    public function test_toglie_i_caratteri_di_controllo_e_tiene_gli_a_capo(): void
    {
        $this->assertSame("Bollettino ufficiale\nArticolo 1", (new PdfText)->tidy("Bo\x00llettino uff\x02iciale\nArticolo 1\x0C"));
    }

    public function test_una_pagina_illeggibile_risulta_vuota(): void
    {
        $this->assertSame('', (new PdfText)->tidy(str_repeat("\x03\x04\x05 a ", 60)));
        $this->assertSame('', (new PdfText)->tidy(str_repeat('GHILQL]LRQL GHO EDQGR ', 20)));
    }

    public function test_tabelle_titoli_e_testo_normale_restano(): void
    {
        foreach ([
            str_repeat('25.62 lavorazioni meccaniche ', 30),
            'ALLEGATO TECNICO',
            str_repeat('Le spese sono ammesse per il progetto. ', 20),
        ] as $text) {
            $this->assertSame(trim($text), (new PdfText)->tidy($text));
        }
    }
}
