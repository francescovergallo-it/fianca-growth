<?php

namespace App\Services\Drive;

use App\Support\TlsVerification;
use Google\Client as GoogleClient;
use Google\Http\MediaFileUpload;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Http\UploadedFile;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;

class GoogleDriveUploader
{
    private const CHUNK_BYTES = 5 * 1024 * 1024;

    public function __construct(private readonly GoogleDriveContext $context) {}

    public function uploadToFolder(string $folderId, UploadedFile $file): ?array
    {
        if (! class_exists(Drive::class) || $folderId === '') {
            return null;
        }

        $drive = $this->buildDriveClient();
        if (! $drive) {
            return null;
        }

        $driveFile = new DriveFile([
            'name' => $file->getClientOriginalName(),
            'parents' => [$folderId],
        ]);

        /*
         * `supportsAllDrives` mancava qui.
         *
         * Senza, in un Drive condiviso la navigazione e il download
         * funzionano e il CARICAMENTO risponde 404: l'errore si sarebbe visto
         * dal primo cliente che allega una fattura, non in collaudo.
         */
        $created = $drive->files->create($driveFile, $this->context->fileOptions([
            'data' => file_get_contents($file->getRealPath()),
            'mimeType' => $file->getMimeType() ?: 'application/octet-stream',
            'uploadType' => 'multipart',
            'fields' => 'id,name,webViewLink',
        ]));

        return [
            'id' => $created->id,
            'name' => $created->name,
            'webViewLink' => $created->webViewLink,
        ];
    }

    public function uploadContentToFolder(
        string $folderId,
        string $filename,
        string $binaryContent,
        string $mimeType = 'application/octet-stream'
    ): ?array {
        if (! class_exists(Drive::class) || $folderId === '') {
            return null;
        }

        $drive = $this->buildDriveClient();
        if (! $drive) {
            return null;
        }

        try {
            $driveFile = new DriveFile([
                'name' => $filename,
                'parents' => [$folderId],
            ]);

            $created = $drive->files->create($driveFile, $this->context->fileOptions([
                'data' => $binaryContent,
                'mimeType' => $mimeType,
                'uploadType' => 'multipart',
                'fields' => 'id,name,webViewLink',
            ]));

            return [
                'id' => $created->id,
                'name' => $created->name,
                'webViewLink' => $created->webViewLink,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Carica un file in una cartella, una volta sola. Restituisce l'id.
     *
     * L'impronta del contenuto resta scritta sul file di Drive: se un tentativo
     * precedente è arrivato in fondo senza che Growth lo sapesse, qui si
     * ritrova quel file invece di caricarne un secondo.
     *
     * @throws RuntimeException con un motivo leggibile
     */
    public function uploadOnce(string $folderId, string $name, string $content, string $mimeType): string
    {
        // Serve lo scope pieno: con `DRIVE_FILE` le cartelle create a mano e
        // poi adottate non si vedono.
        $drive = $this->buildDriveClient(Drive::DRIVE)
            ?? throw new RuntimeException('Credenziali del Drive mancanti o non leggibili.');
        $hash = hash('sha256', $content);

        try {
            $found = $drive->files->listFiles($this->context->listOptions([
                'q' => sprintf(
                    "'%s' in parents and trashed = false and appProperties has { key='growth_sha256' and value='%s' }",
                    addslashes($folderId),
                    $hash
                ),
                'pageSize' => 1,
                'fields' => 'files(id)',
            ]))->getFiles();

            $id = (string) ($found[0]->id ?? '');

            if ($id === '') {
                $file = new DriveFile(['name' => $name, 'parents' => [$folderId], 'appProperties' => ['growth_sha256' => $hash]]);

                $id = strlen($content) > self::CHUNK_BYTES
                    ? $this->uploadInChunks($drive, $file, $content, $mimeType)
                    : (string) $drive->files->create($file, $this->context->fileOptions([
                        'data' => $content,
                        'mimeType' => $mimeType,
                        'uploadType' => 'multipart',
                        'fields' => 'id',
                    ]))->id;
            }
        } catch (Throwable $exception) {
            throw new RuntimeException(DriveFolderProvisioner::readableError($exception), 0, $exception);
        }

        return $id !== '' ? $id : throw new RuntimeException('Il Drive non ha confermato il file copiato.');
    }

    /**
     * I file con questo contenuto caricati da Growth, ovunque nel Drive condiviso.
     *
     * @return array<int, string>
     *
     * @throws RuntimeException con un motivo leggibile
     */
    public function findByHash(string $hash): array
    {
        $drive = $this->buildDriveClient(Drive::DRIVE)
            ?? throw new RuntimeException('Credenziali del Drive mancanti o non leggibili.');
        $ids = [];
        $page = null;

        try {
            do {
                $list = $drive->files->listFiles($this->context->listOptions([
                    'q' => sprintf("trashed = false and appProperties has { key='growth_sha256' and value='%s' }", addslashes($hash)),
                    'pageSize' => 100,
                    'fields' => 'nextPageToken,files(id)',
                    ...($page !== null ? ['pageToken' => $page] : []),
                ]));

                foreach ($list->getFiles() as $file) {
                    $ids[] = (string) $file->id;
                }

                $page = $list->getNextPageToken() ?: null;
            } while ($page !== null);
        } catch (Throwable $exception) {
            throw new RuntimeException(DriveFolderProvisioner::readableError($exception), 0, $exception);
        }

        return $ids;
    }

    /**
     * Sposta un file nel cestino del Drive. Falso se il file non c'è già più.
     *
     * @throws RuntimeException con un motivo leggibile
     */
    public function trash(string $fileId): bool
    {
        $drive = $this->buildDriveClient(Drive::DRIVE)
            ?? throw new RuntimeException('Credenziali del Drive mancanti o non leggibili.');

        try {
            $drive->files->update($fileId, new DriveFile(['trashed' => true]), $this->context->fileOptions(['fields' => 'id']));

            return true;
        } catch (Throwable $exception) {
            if ($exception->getCode() === 404) {
                return false;
            }

            // Per caricare basta un ruolo, per togliere ne serve uno più alto.
            throw new RuntimeException(str_contains($exception->getMessage(), 'insufficientFilePermissions')
                ? 'Accesso negato: per togliere i file al service account serve il ruolo Gestore dei contenuti sul Drive condiviso.'
                : DriveFolderProvisioner::readableError($exception), 0, $exception);
        }
    }

    /**
     * Oltre i 5 MB Google chiede l'invio a pezzi.
     */
    private function uploadInChunks(Drive $drive, DriveFile $file, string $content, string $mimeType): string
    {
        $client = $drive->getClient();
        $client->setDefer(true);

        try {
            /** @var RequestInterface $request Con `setDefer` torna la richiesta, non il file. */
            $request = $drive->files->create($file, $this->context->fileOptions(['fields' => 'id']));
            $upload = new MediaFileUpload($client, $request, $mimeType, $content, true, self::CHUNK_BYTES);
            $upload->setFileSize(strlen($content));

            do {
                $result = $upload->nextChunk();
            } while ($result === false);

            return (string) ($result->id ?? '');
        } finally {
            $client->setDefer(false);
        }
    }

    protected function buildDriveClient(string $scope = Drive::DRIVE_FILE): ?Drive
    {
        $credentials = (string) config('services.google_drive.service_account_credentials');
        if ($credentials === '') {
            return null;
        }

        $credentialsPath = str_starts_with($credentials, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:\\\\/', $credentials) === 1
            ? $credentials
            : base_path($credentials);

        if (! file_exists($credentialsPath)) {
            return null;
        }

        $client = new GoogleClient;
        $client->setAuthConfig($credentialsPath);
        $client->setScopes([$scope]);
        // Anche il service account passa dalla stessa verifica TLS: senza
        // questa riga il client usava le impostazioni di default di Guzzle
        // e ignorava FIANCA_CA_BUNDLE.
        $client->setHttpClient(new GuzzleClient(
            TlsVerification::guzzleOptions('google_workspace')
        ));

        // `impersonatedUser()` restituisce null quando c'e' un Drive
        // condiviso: la' il service account accede come se' stesso.
        $subject = $this->context->impersonatedUser();
        if ($subject !== null) {
            $client->setSubject($subject);
        }

        return new Drive($client);
    }
}
