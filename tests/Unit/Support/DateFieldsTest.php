<?php

namespace Tests\Unit\Support;

use App\Models\GrantExpenseCategory;
use App\Rules\FourDigitYear;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Le date valgono ovunque allo stesso modo: chi aggiunge un campo e si
 * dimentica dell'anno se ne accorge qui.
 */
class DateFieldsTest extends TestCase
{
    public function test_ogni_regola_sulle_date_controlla_l_anno(): void
    {
        $mancanti = [];

        foreach (Finder::create()->files()->in(app_path('Http'))->name('*.php') as $file) {
            foreach (file($file->getPathname()) ?: [] as $numero => $riga) {
                if (preg_match("/=> \['(nullable|required)', 'date'/", $riga) === 1
                    && ! str_contains($riga, 'FourDigitYear')) {
                    $mancanti[] = $file->getRelativePathname().':'.($numero + 1);
                }
            }
        }

        $this->assertSame([], $mancanti);
    }

    public function test_ogni_campo_data_ha_un_limite_sull_anno(): void
    {
        $mancanti = [];

        foreach (Finder::create()->files()->in(resource_path('js'))->name('*.vue') as $file) {
            preg_match_all('/<(?:TextInput|input)\b(?:[^>"]|"[^"]*")*>/', $file->getContents(), $campi);

            foreach ($campi[0] as $campo) {
                if (str_contains($campo, 'type="date"') && ! str_contains($campo, 'max="')) {
                    $mancanti[] = $file->getRelativePathname();
                }
            }
        }

        $this->assertSame([], $mancanti);
    }

    public function test_l_anno_si_controlla_anche_con_l_ora(): void
    {
        $valida = fn (string $data): bool => Validator::make(
            ['d' => $data],
            ['d' => [new FourDigitYear]]
        )->passes();

        $this->assertTrue($valida('2026-12-22T10:30'));
        $this->assertFalse($valida('20260-12-22T10:30'));
        $this->assertFalse($valida('0026-12-22'));
    }

    public function test_un_capitolo_si_presenta_con_codice_e_nome(): void
    {
        $this->assertSame('INN — Innovazione', (new GrantExpenseCategory(['code' => 'INN', 'name' => 'Innovazione']))->label());
        $this->assertSame('Marketing', (new GrantExpenseCategory(['code' => 'Marketing', 'name' => 'Marketing']))->label());
    }
}
