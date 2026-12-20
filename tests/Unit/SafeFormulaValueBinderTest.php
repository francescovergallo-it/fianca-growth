<?php

namespace Tests\Unit;

use App\Support\SafeFormulaValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\TestCase;

class SafeFormulaValueBinderTest extends TestCase
{
    private function bind(mixed $value): Cell
    {
        $sheet = (new Spreadsheet)->getActiveSheet();
        $cell = $sheet->getCell('A1');
        (new SafeFormulaValueBinder)->bindValue($cell, $value);

        return $cell;
    }

    public function test_una_stringa_che_inizia_con_uguale_e_scritta_come_testo(): void
    {
        $cell = $this->bind('=HYPERLINK("http://evil","ok")');

        $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
        $this->assertSame('=HYPERLINK("http://evil","ok")', $cell->getValue());
    }

    public function test_altri_caratteri_pericolosi_sono_testo(): void
    {
        foreach (['+1+1', '@SUM(A1)', "\tcmd", "\rpayload"] as $payload) {
            $this->assertSame(
                DataType::TYPE_STRING,
                $this->bind($payload)->getDataType(),
                "«{$payload}» doveva essere forzato a testo"
            );
        }
    }

    public function test_una_stringa_numerica_negativa_resta_numero(): void
    {
        // I cast decimal di Laravel danno una stringa: una nota di credito
        // arriva come "-120.50" e deve restare numero, o esce dalle somme.
        $cell = $this->bind('-120.50');

        $this->assertSame(DataType::TYPE_NUMERIC, $cell->getDataType());
        $this->assertEqualsWithDelta(-120.50, $cell->getValue(), 0.0001);
    }

    public function test_numeri_interi_e_float_restano_numeri(): void
    {
        $this->assertSame(DataType::TYPE_NUMERIC, $this->bind(42)->getDataType());
        $this->assertSame(DataType::TYPE_NUMERIC, $this->bind(-3.14)->getDataType());
        $this->assertSame(DataType::TYPE_NUMERIC, $this->bind('1500')->getDataType());
    }

    public function test_for_csv_antepone_apice_solo_ai_valori_pericolosi(): void
    {
        $this->assertSame("'=1+1", SafeFormulaValueBinder::forCsv('=1+1'));
        $this->assertSame("'@cmd", SafeFormulaValueBinder::forCsv('@cmd'));

        // Una stringa numerica negativa non è una formula: resta intatta.
        $this->assertSame('-120.50', SafeFormulaValueBinder::forCsv('-120.50'));
        $this->assertSame('Acme S.r.l.', SafeFormulaValueBinder::forCsv('Acme S.r.l.'));
        $this->assertSame('', SafeFormulaValueBinder::forCsv(''));
    }
}
