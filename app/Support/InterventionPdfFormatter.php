<?php

namespace App\Support;

class InterventionPdfFormatter
{
    /** @var array<int, string> */
    public const LEVEL_COLORS = [
        1 => '#C00000',
        2 => '#C55A11',
        3 => '#7B5E00',
        4 => '#375623',
    ];

    /** @var array<int, string> */
    public const LEVEL_LABELS = [
        1 => 'Immediato',
        2 => 'Breve',
        3 => 'Medio',
        4 => 'Strutturale',
    ];

    public static function displayRationale(?string $rationale): string
    {
        if (! is_string($rationale) || trim($rationale) === '') {
            return '';
        }

        $clean = preg_replace('/\s*—\s*\[MASTER_IMPORT[^\]]+\]\s*/u', '', $rationale) ?? $rationale;
        $clean = preg_replace('/\s*\[MASTER_IMPORT[^\]]+\]\s*/u', '', $clean) ?? $clean;

        return trim($clean);
    }

    /**
     * @return list<string>
     */
    public static function displayBullets(?string $body, ?string $processCodes = null): array
    {
        $lines = array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) $body) ?: []));
        $bullets = [];

        foreach ($lines as $line) {
            if (preg_match('/^Collegamento scheda:/iu', $line)) {
                continue;
            }

            $line = trim((string) preg_replace('/^Impatto:\s*/iu', '', $line));
            if ($line === '') {
                continue;
            }

            if ($processCodes && mb_stripos($line, $processCodes) !== false && mb_strlen($line) < 40) {
                continue;
            }

            $bullets[] = $line;
        }

        return array_slice($bullets, 0, 4);
    }

    public static function areaFilterLabel(?array $filterAreas): string
    {
        if (! is_array($filterAreas) || $filterAreas === []) {
            return 'Tutti i reparti (CGE, CCA, UGA, GOC, TEC, SIC, RES)';
        }

        return implode(', ', $filterAreas);
    }

    public static function panLogoPath(): ?string
    {
        $candidates = [
            'C:/PIATTAFORMA4A/public/image/logo_pan.png',
            base_path('../public/image/logo_pan.png'),
            public_path('image/logo_pan.png'),
        ];

        foreach ($candidates as $path) {
            if (! is_file($path)) {
                continue;
            }

            $real = realpath($path);
            if ($real !== false) {
                return str_replace('\\', '/', $real);
            }
        }

        return null;
    }

    /** Percorso relativo al chroot DomPDF (parent di pan4a). */
    public static function panLogoRelativePath(): ?string
    {
        $absolute = self::panLogoPath();
        $chroot = realpath(base_path('..'));
        if ($absolute === null || $chroot === false) {
            return null;
        }

        $chrootNorm = strtolower(str_replace('\\', '/', $chroot));
        $absNorm = strtolower(str_replace('\\', '/', $absolute));
        if (! str_starts_with($absNorm, $chrootNorm)) {
            return null;
        }

        return ltrim(substr(str_replace('\\', '/', $absolute), strlen(str_replace('\\', '/', $chroot))), '/');
    }

    /** Data URI per DomPDF (affidabile su Windows, non dipende da chroot). */
    public static function panLogoDataUri(): ?string
    {
        $path = self::panLogoPath();
        if ($path === null) {
            return null;
        }

        $bytes = @file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode($bytes);
    }
}
