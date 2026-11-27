<?php

namespace App\Services\Grants;

use App\Models\SupplierRelease;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;

/**
 * Il facsimile della liberatoria, in PDF con la carta intestata dello studio.
 *
 * In PDF e non in DOCX: il DOCX richiede una dipendenza che non è stata
 * autorizzata, e il PDF passa dallo stesso posto in cui si producono gli altri
 * documenti con l'intestazione — due generatori darebbero due intestazioni.
 *
 * Il testo: se il bando ha un modello (`supplier_release_template`) vince
 * quello; altrimenti un testo di cortesia, dichiarato come tale sul foglio.
 */
class SupplierReleaseExporter
{
    public function __construct(private readonly SupplierReleaseService $releases) {}

    public function pdf(SupplierRelease $liberatoria): string
    {
        $dati = $this->releases->facsimileData($liberatoria);

        $chroot = str_replace('\\', '/', (string) realpath(base_path('..')));

        return Pdf::loadView('pdf.supplier-release', $dati)
            ->setPaper('a4', 'portrait')
            ->setOption('defaultFont', 'DejaVu Sans')
            ->setOption('isHtml5ParserEnabled', true)
            ->setOption('isRemoteEnabled', false)
            ->setOption('chroot', $chroot ?: base_path())
            ->output();
    }

    public function filename(SupplierRelease $liberatoria): string
    {
        $fornitore = $liberatoria->supplier->name
            ?? $liberatoria->procurement->supplier->name
            ?? 'fornitore';

        return 'liberatoria-facsimile-'.Str::slug($fornitore).'.pdf';
    }
}
