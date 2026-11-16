<?php

namespace App\Services\Documents\Scanners;

use App\Services\Documents\Contracts\FileScanner;
use App\Services\Documents\Contracts\ScanVerdict;
use Illuminate\Support\Facades\Log;

/**
 * Implementazione predefinita: non scansiona nulla.
 *
 * Restituisce `notRun` e NON `clean`, perché dichiarare pulito un file che
 * nessuno ha esaminato è una bugia che l'interfaccia poi ripete all'operatore.
 *
 * Registra una riga di log per ogni file: serve a sapere, il giorno in cui si
 * attiva uno scanner vero, quanti file sono passati senza controllo.
 */
class NullFileScanner implements FileScanner
{
    public function scan(string $absolutePath): ScanVerdict
    {
        Log::info('[FileScanner] Nessuna scansione configurata.', [
            'file' => basename($absolutePath),
        ]);

        return ScanVerdict::notRun('Nessuno scanner configurato.');
    }
}
