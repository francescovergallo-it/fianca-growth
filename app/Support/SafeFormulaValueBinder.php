<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

/**
 * Impedisce l'iniezione di formule nei fogli XLSX.
 *
 * Il binder predefinito tratta come formula ogni stringa che inizia con «=»:
 * un nome fornitore o un numero fattura presi da un XML caricato, come
 * `=HYPERLINK(...)` o `=SUM((`, diventerebbero formule — un foglio che apre
 * link verso l'esterno, o che non si genera più e blocca il rendiconto a
 * ridosso della scadenza.
 *
 * Qui una stringa che inizia con un carattere pericoloso (`= + - @`, tab o
 * ritorno a capo) viene scritta come testo letterale, senza apostrofo
 * visibile. I numeri veri passano invariati al binder predefinito, così le
 * colonne di importo restano numeri.
 */
class SafeFormulaValueBinder extends DefaultValueBinder
{
    public function bindValue(Cell $cell, mixed $value = null): bool
    {
        if (is_string($value) && $value !== '' && preg_match('/^[=+\-@\t\r]/', $value) === 1) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    /**
     * Rende sicuro un valore scritto in un CSV, dove il binder non passa:
     * anteponendo un apice i fogli di calcolo non lo leggono come formula.
     */
    public static function forCsv(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && preg_match('/^[=+\-@\t\r]/', $value) === 1) {
            return "'".$value;
        }

        return $value;
    }
}
