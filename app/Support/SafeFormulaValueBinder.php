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
 * colonne di importo restano numeri — comprese le stringhe numeriche come
 * «-120.50» (i cast `decimal` di Laravel danno una stringa), che altrimenti
 * un «-» iniziale farebbe scambiare per testo e lascerebbe fuori dalle somme.
 */
class SafeFormulaValueBinder extends DefaultValueBinder
{
    public function bindValue(Cell $cell, mixed $value = null): bool
    {
        if ($this->isDangerous($value)) {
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
        if (self::isDangerousValue($value)) {
            return "'".$value;
        }

        return $value;
    }

    private function isDangerous(mixed $value): bool
    {
        return self::isDangerousValue($value);
    }

    /**
     * Una stringa è pericolosa solo se inizia con un carattere da formula e
     * non è un numero: `is_numeric` esclude importi come «-120.50» o «+3,14»
     * numerici, che non possono contenere una formula.
     */
    private static function isDangerousValue(mixed $value): bool
    {
        return is_string($value)
            && $value !== ''
            && ! is_numeric($value)
            && preg_match('/^[=+\-@\t\r]/', $value) === 1;
    }
}
