<?php

namespace App\Services\Documents\Contracts;

use App\Models\ClientDocument;

/**
 * Esito di una scansione antivirus.
 *
 * `failed` non è `clean`: un guasto dello scanner lascia il file in stato
 * incerto, e l'interfaccia lo dice invece di rassicurare.
 */
final class ScanVerdict
{
    private function __construct(
        public readonly string $status,
        public readonly ?string $detail = null,
    ) {}

    public static function clean(?string $detail = null): self
    {
        return new self(ClientDocument::SCAN_CLEAN, $detail);
    }

    public static function infected(string $detail): self
    {
        return new self(ClientDocument::SCAN_INFECTED, $detail);
    }

    public static function failed(string $detail): self
    {
        return new self(ClientDocument::SCAN_FAILED, $detail);
    }

    public static function notRun(?string $detail = null): self
    {
        return new self(ClientDocument::SCAN_NOT_RUN, $detail);
    }

    public function isInfected(): bool
    {
        return $this->status === ClientDocument::SCAN_INFECTED;
    }
}
