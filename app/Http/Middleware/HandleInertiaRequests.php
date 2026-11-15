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
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user(),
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
