<?php

namespace App\Services\Drive;

use App\Support\SecretSanitizer;
use App\Support\TlsVerification;
use Google\Client as GoogleClient;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use Google\Service\Exception as GoogleServiceException;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Log;

class GoogleDriveVisuraFetcher
{
    private ?string $lastFailureReason = null;

    public function __construct(private readonly GoogleDriveContext $context) {}

    public function fetchLatestVisuraDocument(?string $folderId, string $companyName): ?array
    {
        $this->lastFailureReason = null;

        if (! $folderId) {
            $this->lastFailureReason = 'Cartella Drive non configurata.';

            return null;
        }

        if (! class_exists(Drive::class)) {
            Log::warning('google/apiclient non installato: impossibile leggere visura da Drive.');
            $this->lastFailureReason = 'Libreria Google API client non installata.';

            return null;
        }

        $credentials = config('services.google_drive.service_account_credentials');
        if (! is_string($credentials) || $credentials === '') {
            Log::warning('Credenziali Google Drive non configurate.');
            $this->lastFailureReason = 'Credenziali Google Drive non configurate.';

            return null;
        }

        $credentialsPath = str_starts_with($credentials, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:\\\\/', $credentials) === 1
            ? $credentials
            : base_path($credentials);

        if (! file_exists($credentialsPath)) {
            Log::warning('File credenziali Google Drive non trovato.', ['path' => $credentialsPath]);
            $this->lastFailureReason = 'File credenziali Google Drive non trovato.';

            return null;
        }

        try {
            $client = new GoogleClient;
            $client->setAuthConfig($credentialsPath);
            $client->setScopes([Drive::DRIVE_READONLY]);
            $client->setHttpClient(new GuzzleClient([
                'verify' => $this->resolveSslVerify(),
            ]));

            // Null con un Drive condiviso: la' si accede come service
            // account, non come utente.
            $subject = $this->context->impersonatedUser();
            if ($subject !== null) {
                $client->setSubject($subject);
            }

            $drive = new Drive($client);

            $query = sprintf(
                "'%s' in parents and trashed = false and mimeType != 'application/vnd.google-apps.folder'",
                addslashes($folderId)
            );

            $files = $drive->files->listFiles($this->context->listOptions([
                'q' => $query,
                'orderBy' => 'modifiedTime desc',
                'pageSize' => 20,
                'fields' => 'files(id,name,mimeType,modifiedTime,shortcutDetails)',
            ]))->getFiles();

            if (empty($files)) {
                $this->lastFailureReason = 'Nessun file trovato nella cartella Drive selezionata.';

                return null;
            }

            $candidate = $this->selectBestCandidate($files, $companyName);
            if (! $candidate) {
                $this->lastFailureReason = 'Nessun file visura compatibile trovato nella cartella.';

                return null;
            }

            $mimeType = (string) ($candidate->mimeType ?? 'application/octet-stream');
            $content = '';

            if (str_starts_with($mimeType, 'application/vnd.google-apps')) {
                if ($mimeType !== 'application/vnd.google-apps.document') {
                    $this->lastFailureReason = 'Il file visura selezionato e` un Google file non esportabile come PDF.';

                    return null;
                }

                $response = $drive->files->export($candidate->id, 'application/pdf', $this->context->fileOptions());
                $content = (string) $response->getBody();
                $mimeType = 'application/pdf';
            } else {
                $response = $drive->files->get($candidate->id, $this->context->fileOptions(['alt' => 'media']));
                $content = (string) $response->getBody();
            }

            if ($content === '') {
                $this->lastFailureReason = 'Il file visura e` vuoto o non leggibile.';

                return null;
            }

            return [
                'file_id' => $candidate->id,
                'name' => $candidate->name,
                'mime_type' => $mimeType,
                'content' => $content,
            ];
        } catch (GoogleServiceException|\Throwable $e) {
            $safeMessage = SecretSanitizer::sanitize($e->getMessage());
            Log::warning('Errore durante lettura visura da Drive.', [
                'message' => $safeMessage,
            ]);
            $this->lastFailureReason = 'Errore Google Drive: '.$safeMessage;

            return null;
        }
    }

    public function getLastFailureReason(): ?string
    {
        return $this->lastFailureReason;
    }

    public function fetchDocumentByFileId(string $fileId): ?array
    {
        $this->lastFailureReason = null;
        if (trim($fileId) === '') {
            $this->lastFailureReason = 'File ID non valorizzato.';

            return null;
        }

        if (! class_exists(Drive::class)) {
            $this->lastFailureReason = 'Libreria Google API client non installata.';

            return null;
        }

        $credentials = config('services.google_drive.service_account_credentials');
        if (! is_string($credentials) || $credentials === '') {
            $this->lastFailureReason = 'Credenziali Google Drive non configurate.';

            return null;
        }

        $credentialsPath = str_starts_with($credentials, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:\\\\/', $credentials) === 1
            ? $credentials
            : base_path($credentials);

        if (! file_exists($credentialsPath)) {
            $this->lastFailureReason = 'File credenziali Google Drive non trovato.';

            return null;
        }

        try {
            $client = new GoogleClient;
            $client->setAuthConfig($credentialsPath);
            $client->setScopes([Drive::DRIVE_READONLY]);
            $client->setHttpClient(new GuzzleClient([
                'verify' => $this->resolveSslVerify(),
            ]));

            // Null con un Drive condiviso: la' si accede come service
            // account, non come utente.
            $subject = $this->context->impersonatedUser();
            if ($subject !== null) {
                $client->setSubject($subject);
            }

            $drive = new Drive($client);
            $file = $drive->files->get($fileId, $this->context->fileOptions([
                'fields' => 'id,name,mimeType',
            ]));

            $mimeType = (string) ($file->mimeType ?? 'application/octet-stream');
            $content = '';

            if (str_starts_with($mimeType, 'application/vnd.google-apps')) {
                if ($mimeType !== 'application/vnd.google-apps.document') {
                    $this->lastFailureReason = 'Il file Google selezionato non e` esportabile come PDF.';

                    return null;
                }

                $response = $drive->files->export($file->id, 'application/pdf', $this->context->fileOptions());
                $content = (string) $response->getBody();
                $mimeType = 'application/pdf';
            } else {
                $response = $drive->files->get($file->id, $this->context->fileOptions(['alt' => 'media']));
                $content = (string) $response->getBody();
            }

            if ($content === '') {
                $this->lastFailureReason = 'Il file e` vuoto o non leggibile.';

                return null;
            }

            return [
                'file_id' => $file->id,
                'name' => $file->name,
                'mime_type' => $mimeType,
                'content' => $content,
            ];
        } catch (GoogleServiceException|\Throwable $e) {
            $safeMessage = SecretSanitizer::sanitize($e->getMessage());
            $this->lastFailureReason = 'Errore Google Drive: '.$safeMessage;
            Log::warning('Errore durante lettura file Drive da ID.', [
                'message' => $safeMessage,
                'file_id' => $fileId,
            ]);

            return null;
        }
    }

    /**
     * @param  DriveFile[]  $files
     */
    private function selectBestCandidate(array $files, string $companyName): ?DriveFile
    {
        $companyNeedle = mb_strtolower($companyName);
        $preferredMimes = [
            'application/pdf',
            'image/jpeg',
            'image/png',
            'application/vnd.google-apps.document',
        ];

        foreach ($files as $file) {
            $name = mb_strtolower((string) $file->name);
            $mimeType = (string) ($file->mimeType ?? '');
            if (
                str_contains($name, 'visura')
                && ($companyNeedle === '' || str_contains($name, $companyNeedle))
                && in_array($mimeType, $preferredMimes, true)
            ) {
                return $file;
            }
        }

        foreach ($files as $file) {
            $name = mb_strtolower((string) $file->name);
            $mimeType = (string) ($file->mimeType ?? '');
            if (str_contains($name, 'visura') && in_array($mimeType, $preferredMimes, true)) {
                return $file;
            }
        }

        foreach ($files as $file) {
            $mimeType = (string) ($file->mimeType ?? '');
            if (in_array($mimeType, $preferredMimes, true)) {
                return $file;
            }
        }

        return $files[0] ?? null;
    }

    /**
     * Verifica TLS: unica fonte è App\Support\TlsVerification.
     * Puo restituire true, false o il percorso del CA bundle.
     */
    private function resolveSslVerify(): bool|string
    {
        return TlsVerification::for('google_workspace');
    }
}
