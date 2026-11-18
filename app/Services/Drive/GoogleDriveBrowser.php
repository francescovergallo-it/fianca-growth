<?php

namespace App\Services\Drive;

use App\Models\User;
use App\Support\SecretSanitizer;
use App\Support\TlsVerification;
use Google\Client as GoogleClient;
use Google\Service\Drive;
use Google\Service\Exception as GoogleServiceException;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Log;

class GoogleDriveBrowser
{
    private const COMPUTERS_ROOT_ID = '__computers_root__';

    public function __construct(private readonly GoogleDriveContext $context) {}

    public function browse(string $type = 'folder', ?string $parentId = null, ?User $user = null, string $source = 'my_drive'): array
    {
        if (! class_exists(Drive::class)) {
            return [];
        }

        /*
         * Con un Drive condiviso configurato, le origini del Drive personale
         * non si navigano.
         *
         * «Condivisi con me» e «Il mio computer» sono concetti del Drive
         * personale del service account, che e' vuoto: lasciarli navigabili
         * produce tab sempre vuoti che sembrano un guasto. E permettere di
         * SELEZIONARE una cartella fuori dal Drive condiviso rimetterebbe i
         * documenti di un cliente nel posto da cui li stiamo togliendo.
         */
        if (! $this->context->allowsSource($source)) {
            return [];
        }

        try {
            $client = $this->resolveClient($user);
            if (! $client) {
                return [];
            }

            $drive = new Drive($client);

            // `rootId()` e' il Drive condiviso quando c'e', altrimenti 'root'.
            $parent = $parentId && trim($parentId) !== ''
                ? trim($parentId)
                : $this->context->rootId();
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
            $options = $this->context->listOptions([
                'q' => $query,
                'orderBy' => 'folder,name',
                'pageSize' => 100,
                'fields' => 'files(id,name,mimeType,webViewLink,parents,shortcutDetails(targetId,targetMimeType))',
            ]);

            $files = $drive->files->listFiles($options)->getFiles();

            // In root mostriamo anche "Condivisi con me" nel tab principale.
            // Non con un Drive condiviso: la' quel tab non e' navigabile.
            if ($parent === 'root' && $source === 'my_drive' && ! $this->context->usesSharedDrive()) {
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

            /*
             * L'elenco dei Drive condivisi, solo in modalita' Drive personale.
             *
             * Con `GOOGLE_DRIVE_SHARED_DRIVE_ID` impostato la navigazione
             * parte GIA' dentro quel Drive: elencarlo qui lo mostrerebbe come
             * figlio di se' stesso. E mostrare gli ALTRI Drive condivisi di cui
             * il service account e' membro farebbe scegliere una cartella
             * fuori dal perimetro dei documenti dei clienti — un caricamento
             * finito nel posto sbagliato che nessuno nota.
             */
            if ($parent === 'root'
                && ! $this->context->usesSharedDrive()
                && in_array($source, ['my_drive', 'shared_drives'], true)) {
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
            $oauthClient = new GoogleClient;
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

        $client = new GoogleClient;
        $client->setAuthConfig($credentialsPath);
        $client->setScopes([Drive::DRIVE_READONLY]);
        $client->setHttpClient(new GuzzleClient([
            'verify' => $this->resolveSslVerify(),
        ]));

        // Null con un Drive condiviso.
        $subject = $this->context->impersonatedUser();
        if ($subject !== null) {
            $client->setSubject($subject);
        }

        return $client;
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
