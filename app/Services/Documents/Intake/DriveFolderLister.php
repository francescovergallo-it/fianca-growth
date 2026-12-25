<?php

namespace App\Services\Documents\Intake;

use App\Models\Client;
use App\Models\DriveFolder;
use App\Models\GrantApplication;
use App\Models\Project;
use App\Models\User;
use App\Services\Documents\Import\DocumentFolderImporter;
use App\Services\Drive\GoogleDriveBrowser;
use RuntimeException;

/**
 * Elenca i file di una cartella del Drive e delle sue sottocartelle.
 *
 * Solo lettura. Una cartella che non si riesce a leggere è un errore detto
 * per nome, mai una cartella vuota.
 */
class DriveFolderLister
{
    private const MAX_DEPTH = 10;

    private const MAX_FOLDERS = 2000;

    private const GOOGLE_DOCUMENT = 'application/vnd.google-apps.document';

    public function __construct(private readonly GoogleDriveBrowser $browser) {}

    /**
     * @param  callable(list<array{id: string, name: string, path: string, stamp: string, size: int, accepted: bool}>): void  $each  una chiamata per cartella
     * @return array{name: string, complete: bool, problems: list<string>}
     *
     * @throws RuntimeException se non si legge la cartella di partenza
     */
    public function walk(string $folderId, ?User $user, callable $each): array
    {
        if ($this->isForbidden($folderId, $user)) {
            throw new RuntimeException('Questa cartella è di un\'azienda che non segui.');
        }

        $name = $this->browser->folderName($folderId);
        $queue = [['id' => $folderId, 'path' => '', 'depth' => 0]];
        $seen = [$folderId => true];
        $problems = [];
        $complete = true;

        while (($folder = array_shift($queue)) !== null) {
            $label = "«{$folder['path']}»";

            if ($this->isForbidden($folder['id'], $user)) {
                $problems[] = "{$label}: è di un'azienda che non segui, non letta.";

                continue;
            }

            try {
                $items = $this->browser->listFolder($folder['id']);
            } catch (RuntimeException $exception) {
                if ($folder['depth'] === 0) {
                    throw $exception;
                }

                $complete = false;
                $problems[] = "{$label}: non si è riusciti a leggerla. Premi «Riprendi».";

                continue;
            }

            $files = [];

            foreach ($items as $item) {
                if ($item['folder_id'] !== null) {
                    if (isset($seen[$item['folder_id']])) {
                        continue;
                    }

                    if ($folder['depth'] >= self::MAX_DEPTH || count($seen) >= self::MAX_FOLDERS) {
                        $problems[] = '«'.ltrim($folder['path'].'/'.$item['name'], '/').'»: ci sono troppe cartelle una dentro l\'altra, non letta. Aggiungila da sola.';

                        continue;
                    }

                    $seen[$item['folder_id']] = true;
                    $queue[] = [
                        'id' => $item['folder_id'],
                        'path' => ltrim($folder['path'].'/'.$item['name'], '/'),
                        'depth' => $folder['depth'] + 1,
                    ];

                    continue;
                }

                // I file che Office lascia mentre un documento è aperto.
                if (str_starts_with($item['name'], '~$')) {
                    continue;
                }

                $isGoogleDocument = $item['mime_type'] === self::GOOGLE_DOCUMENT;

                $files[] = [
                    'id' => $item['id'],
                    'name' => $item['name'].($isGoogleDocument ? '.pdf' : ''),
                    'path' => $folder['path'],
                    'stamp' => $item['stamp'],
                    'size' => $item['size'],
                    'accepted' => $isGoogleDocument
                        || in_array(mb_strtolower(pathinfo($item['name'], PATHINFO_EXTENSION)), DocumentFolderImporter::ESTENSIONI, true),
                ];
            }

            $each($files);
        }

        return ['name' => $name, 'complete' => $complete, 'problems' => $problems];
    }

    /** L'id di una cartella, dal suo link o dall'id stesso. */
    public static function folderId(string $value): ?string
    {
        $value = trim($value);

        return preg_match('~(?:/folders/|[?&]id=|^)([A-Za-z0-9_-]{10,})(?=$|[/?&#])~', $value, $m) === 1 ? $m[1] : null;
    }

    /** Una cartella che Growth sa essere di un altro studio, o di un'azienda che la persona non segue. */
    private function isForbidden(string $folderId, ?User $user): bool
    {
        $folder = DriveFolder::query()->withoutGlobalScopes()->where('drive_folder_id', $folderId)->first();

        if ($folder === null || $folder->isStudioNode()) {
            return $folder !== null && $user !== null && $folder->tenant_id !== $user->tenant_id;
        }

        if ($user !== null && $folder->tenant_id !== $user->tenant_id) {
            return true;
        }

        $visible = $user?->visibleClientIds();

        if ($visible === null) {
            return false;
        }

        $owner = $folder->owner()->withoutGlobalScopes()->first();
        $clientId = match (true) {
            $owner instanceof Client => $owner->id,
            $owner instanceof Project, $owner instanceof GrantApplication => $owner->client_id,
            default => null,
        };

        return $clientId !== null && ! in_array((int) $clientId, array_map('intval', $visible), true);
    }
}
