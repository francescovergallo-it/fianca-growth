<?php

namespace App\Services\Documents\Import;

use App\Models\ImportBatch;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Una cartella locale, letta ricorsivamente.
 *
 * Il NAS non si collega alla piattaforma: il personale copia i file in una
 * cartella, e da lì si importa.
 */
class LocalFolderSource implements ImportSource
{
    public function __construct(private readonly string $path) {}

    public function origin(): string
    {
        return ImportBatch::SOURCE_FOLDER;
    }

    public function label(): string
    {
        return $this->path;
    }

    public function exists(): bool
    {
        return is_dir($this->path);
    }

    public function files(): iterable
    {
        $trovati = [];

        $iteratore = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->path, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iteratore as $voce) {
            if (! $voce instanceof SplFileInfo || ! $voce->isFile()) {
                continue;
            }

            $trovati[] = ['name' => $voce->getFilename(), 'path' => $voce->getPathname()];
        }

        usort($trovati, fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return $trovati;
    }

    public function problems(): array
    {
        return [];
    }
}
