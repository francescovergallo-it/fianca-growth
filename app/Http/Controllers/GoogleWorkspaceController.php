<?php

namespace App\Http\Controllers;

use App\Support\SecretSanitizer;
use Google\Client as GoogleClient;
use Google\Service\Drive;
use Google\Service\Oauth2;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class GoogleWorkspaceController extends Controller
{
    public function connect(Request $request): RedirectResponse
    {
        $client = $this->buildClient();
        $client->setState((string) $request->user()?->id);

        return redirect()->away($client->createAuthUrl());
    }

    public function callback(Request $request): RedirectResponse
    {
        $code = (string) $request->query('code', '');
        if ($code === '') {
            return redirect()->route('projects.index')->with('error', 'Autorizzazione Google annullata o non valida.');
        }

        $client = $this->buildClient();
        try {
            $token = $client->fetchAccessTokenWithAuthCode($code);
        } catch (Throwable $exception) {
            Log::warning('Google Workspace token exchange failed', [
                'message' => SecretSanitizer::sanitize($exception->getMessage()),
                'user_id' => $request->user()?->id,
            ]);

            return redirect()->route('projects.index')->with(
                'error',
                'Connessione Google non riuscita: verifica Client ID/Secret OAuth e Redirect URI nelle impostazioni Google Cloud.'
            );
        }

        if (isset($token['error'])) {
            return redirect()->route('projects.index')->with('error', 'Errore durante autorizzazione Google Workspace.');
        }

        $client->setAccessToken($token);
        $oauth = new Oauth2($client);
        $profile = $oauth->userinfo->get();

        $user = $request->user();
        if (! $user) {
            return redirect()->route('login');
        }

        $user->forceFill([
            'google_workspace_id' => (string) ($profile->id ?? ''),
            'google_workspace_email' => (string) ($profile->email ?? ''),
            'google_workspace_token' => $token,
            'google_workspace_connected_at' => now(),
        ])->save();

        return redirect()->route('projects.create')->with('success', 'Google Workspace collegato con successo.');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $request->user()?->forceFill([
            'google_workspace_id' => null,
            'google_workspace_email' => null,
            'google_workspace_token' => null,
            'google_workspace_connected_at' => null,
        ])->save();

        return back()->with('success', 'Collegamento Google Workspace rimosso.');
    }

    private function buildClient(): GoogleClient
    {
        $client = new GoogleClient;
        $client->setClientId((string) config('services.google_workspace.client_id'));
        $client->setClientSecret((string) config('services.google_workspace.client_secret'));

        $configuredRedirectUri = (string) config('services.google_workspace.redirect_uri');
        $redirectUri = filter_var($configuredRedirectUri, FILTER_VALIDATE_URL)
            ? $configuredRedirectUri
            : route('google-workspace.callback', absolute: true);

        $client->setRedirectUri($redirectUri);
        $client->setAccessType('offline');
        $client->setPrompt('consent');
        $client->setScopes([
            Drive::DRIVE_READONLY,
            'https://www.googleapis.com/auth/userinfo.email',
            'https://www.googleapis.com/auth/userinfo.profile',
        ]);

        $sslVerify = config('services.google_workspace.ssl_verify');
        if ($sslVerify === null || $sslVerify === '') {
            $sslVerify = ! app()->environment('local');
        } else {
            $sslVerify = filter_var($sslVerify, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;
        }

        $client->setHttpClient(new GuzzleClient([
            'verify' => $sslVerify,
        ]));

        return $client;
    }
}
