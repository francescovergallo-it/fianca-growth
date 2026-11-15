<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                // Allowlist esplicita: il modello User intero esporrebbe al
                // frontend anche google_workspace_token e i preset interni.
                'user' => $user === null ? null : [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role?->value,
                    'role_label' => $user->role?->label(),
                    'client_id' => $user->client_id,
                    'client_sub_role' => $user->client_sub_role?->value,
                    'must_change_password' => (bool) $user->must_change_password,
                    'google_workspace_connected' => filled($user->google_workspace_id),
                ],
                // Permessi grossolani per nascondere i comandi nell'interfaccia.
                // Il controllo vincolante resta lato server (policy e middleware).
                'can' => [
                    'manage' => (bool) $user?->canWrite(),
                    'is_admin' => (bool) $user?->isAdmin(),
                    'is_viewer' => (bool) $user?->isViewer(),
                    'is_client' => (bool) $user?->isClientUser(),
                    'export_bulk' => (bool) $user?->canWrite(),
                ],
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'ownerCompany' => [
                'display_name' => (string) config('owner_company.display_name', 'PAN 4A'),
                'address' => (string) config('owner_company.address', ''),
                'city' => (string) config('owner_company.city', ''),
                'province' => (string) config('owner_company.province', ''),
                'vat_number' => (string) config('owner_company.vat_number', ''),
                'rea_number' => (string) config('owner_company.rea_number', ''),
                'pec' => (string) config('owner_company.pec', ''),
                'email' => (string) config('owner_company.email', ''),
                'sdi_code' => (string) config('owner_company.sdi_code', ''),
                'website_url' => (string) config('owner_company.website_url', ''),
                'personal_website_url' => (string) config('owner_company.personal_website_url', ''),
            ],
        ];
    }
}
