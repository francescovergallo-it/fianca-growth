<?php

namespace Tests\Unit\Services\Grants;

use App\Services\Grants\Space\GrantFaqService;
use App\Services\Grants\Space\PageSearch;
use PHPUnit\Framework\Attributes\DataProvider;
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

    #[DataProvider('coppie')]
    public function test_due_domande_si_somigliano_per_l_argomento_non_per_le_parole_di_ogni_domanda(string $one, string $other, bool $similar): void
    {
        $this->assertSame($similar, (new PageSearch)->likeness($one, $other) >= GrantFaqService::SIMILAR);
    }

    /** @return array<int, array{0: string, 1: string, 2: bool}> */
    public static function coppie(): array
    {
        return [
            ['Quali spese di formazione sono ammesse?', 'Quali spese di consulenza sono ammesse?', false],
            ['Le consulenze sono ammissibili?', 'Quali spese di consulenza sono ammesse?', true],
            ['Quali spese sono ammesse?', 'Quali spese di consulenza sono ammesse?', false],
            ['Qual è il contributo massimo?', 'Qual è il contributo minimo?', false],
            ['Quanto dura il vincolo sui beni?', 'Per quanti anni dura il vincolo sui beni acquistati?', true],
        ];
    }

    public function test_chi_chiede_se_puo_partecipare_riceve_anche_i_requisiti_dell_allegato(): void
    {
        $pagine = array_map(fn (array $page): array => [...$page, 'text' => 'Partecipare con fatturato medio, impresa piccola. '.$page['text']], $this->pagine());
        $pagine[] = ['ref' => 'D2', 'page' => 1, 'text' => str_repeat('Modulo da compilare. ', 30)];
        $pagine[] = ['ref' => 'D2', 'page' => 2, 'text' => 'Requisiti: il proponente è in regime di contabilità ordinaria. '.str_repeat('Modulo da compilare. ', 30)];
        $trovate = fn (string $domanda): array => array_map(fn (array $page): string => $page['ref'].'-'.$page['page'], (new PageSearch)->select($pagine, $domanda, 1200));

        $this->assertContains('D2-2', $trovate('Un\'impresa piccola con fatturato medio basso può partecipare?'));
        $this->assertNotContains('D2-2', $trovate('Come si calcola il fatturato medio?'));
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
