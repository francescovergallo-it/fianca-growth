<?php

namespace App\Support;

/**
 * Che file si possono caricare, detto prima di sceglierli.
 */
class UploadRules
{
    /** @return array{accept: string, text: string} */
    public static function document(): array
    {
        return [
            'accept' => '.pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx,.xml,.p7m,.zip',
            'text' => 'PDF, foto (JPG o PNG), Word, Excel, XML, P7M o ZIP. Massimo '.self::maxMegabytes().' MB.',
        ];
    }

    /** @return array{accept: string, text: string} */
    public static function invoice(): array
    {
        return [
            'accept' => '.pdf,.xml,.p7m,.p7s',
            'text' => 'PDF oppure fattura elettronica (XML o P7M). Al massimo 20 file per volta, '.self::maxMegabytes().' MB ciascuno.',
        ];
    }

    private static function maxMegabytes(): int
    {
        return (int) round((int) config('finanza.documents.max_file_size_kb', 20480) / 1024);
    }
}
