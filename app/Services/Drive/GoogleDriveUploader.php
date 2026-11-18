<?php

namespace App\Services\Drive;

use App\Support\TlsVerification;
use Google\Client as GoogleClient;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Http\UploadedFile;
use Throwable;

class GoogleDriveUploader
{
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

    private function buildDriveClient(): ?Drive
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
        $client->setScopes([Drive::DRIVE_FILE]);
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
