<?php

namespace App\Services\Drive;

use Google\Client as GoogleClient;
use Google\Service\Drive;
use Google\Service\Exception as GoogleServiceException;
use GuzzleHttp\Client as GuzzleClient;
use App\Models\User;
use App\Support\SecretSanitizer;
use Illuminate\Support\Facades\Log;

class GoogleDriveBrowser
{
    private const COMPUTERS_ROOT_ID = '__computers_root__';

    public function browse(string $type = 'folder', ?string $parentId = null, ?User $user = null, string $source = 'my_drive'): array
    {
        if (! class_exists(Drive::class)) {
            return [];
        }

        try {
            $client = $this->resolveClient($user);
            if (! $client) {
                return [];
            }

            $drive = new Drive($client);
            $parent = $parentId && trim($parentId) !== '' ? trim($parentId) : 'root';
            $configuredBrowserRootFolderId = (string) config('services.google_drive.browser_root_folder_id', '');
            $folderQuery = "mimeType = 'application/vnd.google-apps.folder'";
            $folderShortcutQuery = "(mimeType = 'application/vnd.google-apps.shortcut' and shortcutDetails.targetMimeType = 'application/vnd.google-apps.folder')";
            $fileQuery = "mimeType != 'application/vnd.google-apps.folder'";
            $typeQuery = $type === 'file'
                ? "({$folderQuery} or {$fileQuery})"
                : "({$folderQuery} or {$folderShortcutQuery})";
            $query = sprintf("'%s' in parents and trashed = false and %s", addslashes($parent), $typeQuery);
            if ($source === 'computers' && $parent === 'root') {
                // Google Drive non espone "Computer" come root navigabile standard via API.
                // Presentiamo un nodo virtuale e carichiamo i contenuti al click su "Apri".
                return [[
                    'id' => self::COMPUTERS_ROOT_ID,
                    'target_id' => $configuredBrowserRootFolderId !== '' ? $configuredBrowserRootFolderId : self::COMPUTERS_ROOT_ID,
                    'name' => 'Il mio computer',
                    'mime_type' => 'application/vnd.google-apps.folder',
                    'web_view_link' => '',
                    'is_folder' => true,
                    'is_shortcut' => false,
                    'is_virtual' => true,
                    'can_select' => false,
                ]];
            }
            if ($source === 'computers' && $parent === self::COMPUTERS_ROOT_ID) {
                $query = "trashed = false and mimeType = 'application/vnd.google-apps.folder' and 'me' in owners";
            }
            if ($source === 'shared_with_me' && $parent === 'root') {
                $query = sprintf(
                    'sharedWithMe = true and trashed = false and %s',
                    $type === 'file'
                        ? "(mimeType = 'application/vnd.google-apps.folder' or mimeType != 'application/vnd.google-apps.folder')"
                        : "(mimeType = 'application/vnd.google-apps.folder' or (mimeType = 'application/vnd.google-apps.shortcut' and shortcutDetails.targetMimeType = 'application/vnd.google-apps.folder'))"
                );
            }
            $options = [
                'q' => $query,
                'orderBy' => 'folder,name',
                'pageSize' => 100,
                'supportsAllDrives' => true,
                'includeItemsFromAllDrives' => true,
                'fields' => 'files(id,name,mimeType,webViewLink,parents,shortcutDetails(targetId,targetMimeType))',
            ];

            $files = $drive->files->listFiles($options)->getFiles();

            // In root mostriamo anche "Condivisi con me" nel tab principale.
            if ($parent === 'root' && $source === 'my_drive') {
                $sharedQuery = sprintf(
                    'sharedWithMe = true and trashed = false and %s',
                    $type === 'file'
                        ? "(mimeType = 'application/vnd.google-apps.folder' or mimeType != 'application/vnd.google-apps.folder')"
                        : "(mimeType = 'application/vnd.google-apps.folder' or (mimeType = 'application/vnd.google-apps.shortcut' and shortcutDetails.targetMimeType = 'application/vnd.google-apps.folder'))"
                );

                $sharedFiles = $drive->files->listFiles([
                    ...$options,
                    'q' => $sharedQuery,
                ])->getFiles();

                $files = collect($files ?? [])->merge($sharedFiles ?? [])->all();
            }

            $items = collect($files)
                ->map(function ($file): array {
                    $mimeType = (string) ($file->mimeType ?? '');
                    $shortcutTargetMimeType = (string) ($file->shortcutDetails->targetMimeType ?? '');
                    $shortcutTargetId = (string) ($file->shortcutDetails->targetId ?? '');
                    $isShortcutToFolder = $mimeType === 'application/vnd.google-apps.shortcut'
                        && $shortcutTargetMimeType === 'application/vnd.google-apps.folder';

                    return [
                        'id' => (string) ($file->id ?? ''),
                        'target_id' => $isShortcutToFolder ? $shortcutTargetId : null,
                        'name' => (string) ($file->name ?? ''),
                        'mime_type' => $mimeType,
                        'web_view_link' => (string) ($file->webViewLink ?? ''),
                        'is_folder' => $mimeType === 'application/vnd.google-apps.folder' || $isShortcutToFolder,
                        'is_shortcut' => $isShortcutToFolder,
                        'is_virtual' => false,
                        'can_select' => true,
                    ];
                })
                ->filter(fn (array $item): bool => $item['id'] !== '')
                ->values();

            // Nel tab dedicato (o nel tab principale) mostra i Drive condivisi in root.
            if ($parent === 'root' && in_array($source, ['my_drive', 'shared_drives'], true)) {
                $sharedDrives = $drive->drives->listDrives([
                    'pageSize' => 100,
                    'fields' => 'drives(id,name)',
                ])->getDrives();

                $driveItems = collect($sharedDrives)->map(fn ($sharedDrive): array => [
                    'id' => (string) ($sharedDrive->id ?? ''),
                    'name' => 'Drive condiviso: '.(string) ($sharedDrive->name ?? 'Senza nome'),
                    'mime_type' => 'application/vnd.google-apps.folder',
                    'web_view_link' => '',
                    'is_folder' => true,
                ]);

                $items = $driveItems
                    ->merge($items)
                    ->unique('id')
                    ->values();
            }

            return $items->all();
        } catch (GoogleServiceException|\Throwable $exception) {
            Log::warning('Errore browse Google Drive', [
                'message' => SecretSanitizer::sanitize($exception->getMessage()),
            ]);

            return [];
        }
    }

    private function resolveClient(?User $user): ?GoogleClient
    {
        if ($user && is_array($user->google_workspace_token)) {
            $oauthClient = new GoogleClient();
            $oauthClient->setClientId((string) config('services.google_workspace.client_id'));
            $oauthClient->setClientSecret((string) config('services.google_workspace.client_secret'));
            $oauthClient->setScopes([Drive::DRIVE_READONLY]);
            $oauthClient->setHttpClient(new GuzzleClient([
                'verify' => $this->resolveSslVerify(),
            ]));
            $oauthClient->setAccessToken($user->google_workspace_token);

            if ($oauthClient->isAccessTokenExpired()) {
                $refreshToken = (string) data_get($user->google_workspace_token, 'refresh_token', '');
                if ($refreshToken !== '') {
                    $newToken = $oauthClient->fetchAccessTokenWithRefreshToken($refreshToken);
                    if (! isset($newToken['error'])) {
                        $merged = array_merge($user->google_workspace_token, $newToken);
                        if (! isset($merged['refresh_token'])) {
                            $merged['refresh_token'] = $refreshToken;
                        }
                        $user->forceFill([
                            'google_workspace_token' => $merged,
                            'google_workspace_connected_at' => now(),
                        ])->save();
                        $oauthClient->setAccessToken($merged);
                    }
                }
            }

            if (! $oauthClient->isAccessTokenExpired()) {
                return $oauthClient;
            }
        }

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

        $client = new GoogleClient();
        $client->setAuthConfig($credentialsPath);
        $client->setScopes([Drive::DRIVE_READONLY]);
        $client->setHttpClient(new GuzzleClient([
            'verify' => $this->resolveSslVerify(),
        ]));

        $subject = config('services.google_drive.impersonated_user');
        if (is_string($subject) && $subject !== '') {
            $client->setSubject($subject);
        }

        return $client;
    }

    private function resolveSslVerify(): bool
    {
        $sslVerify = config('services.google_workspace.ssl_verify');
        if ($sslVerify === null || $sslVerify === '') {
            return ! app()->environment('local');
        }

        return filter_var($sslVerify, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;
    }
}
