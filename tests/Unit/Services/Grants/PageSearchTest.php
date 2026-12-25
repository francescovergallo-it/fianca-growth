<?php

namespace Tests\Unit\Services\Grants;

use App\Services\Grants\Space\PageSearch;
use PHPUnit\Framework\TestCase;

class PageSearchTest extends TestCase
{
    /** @return list<array{ref: string, page: int, text: string}> */
    private function pagine(): array
    {
        $riempitivo = str_repeat('Testo generico senza niente di utile. ', 20);
        $pagine = [];

        for ($page = 1; $page <= 20; $page++) {
            $pagine[] = ['ref' => 'D1', 'page' => $page, 'text' => match ($page) {
                7 => 'Articolo 7. Le consulenze specialistiche sono ammesse entro il 4%. ',
                15 => 'Codice ATECO 25.62 ammesso. ',
                default => '',
            }.$riempitivo];
        }

        return $pagine;
    }

    /** @return list<int> */
    private function scelte(string $domanda, int $token = 600): array
    {
        return array_column((new PageSearch)->select($this->pagine(), $domanda, $token), 'page');
    }

    public function test_se_tutto_entra_si_manda_tutto(): void
    {
        $this->assertCount(20, $this->scelte('qualunque cosa', 1_000_000));
    }

    public function test_trova_singolare_e_plurale_e_porta_la_pagina_dopo(): void
    {
        $scelte = $this->scelte('Quanto si può spendere per la consulenza specialistica?');

        $this->assertContains(7, $scelte);
        $this->assertContains(8, $scelte);
    }

    public function test_trova_articoli_e_codici(): void
    {
        $this->assertContains(7, $this->scelte('Che dice l\'art. 7?'));
        $this->assertContains(15, $this->scelte('Il 25.62 è ammesso?'));
    }

    public function test_non_supera_mai_lo_spazio_e_resta_in_ordine(): void
    {
        $scelte = $this->scelte('consulenze e codice 25.62', 900);
        $ordinate = $scelte;
        sort($ordinate);

        $this->assertSame($ordinate, $scelte);
        $this->assertLessThanOrEqual(3, count($scelte));
        $this->assertNotSame([], $this->scelte('parola introvabile'));
    }
}
