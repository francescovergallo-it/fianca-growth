<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * L'Area Cliente vista da un operatore, in sola lettura.
 *
 * Tre difese, ognuna basta da sola:
 * - passano solo le pagine elencate, e solo in lettura;
 * - alla pagina si presenta un utente cliente finto, mai salvato: vede
 *   esattamente quello che vedrebbe il cliente, niente di più;
 * - quello che una pagina scrive aprendosi («letto il…») viene annullato,
 *   altrimenti il cliente risulterebbe aver letto cose che non ha letto.
 *
 * Senza la vista accesa l'operatore resta fuori come prima.
 */
class PreviewClientArea
{
    public const SESSION_KEY = 'client_preview_id';

    /** Non i download, né «apri notifica», né l'assistente. */
    private const PAGES = [
        'client-area.index',
        'client-area.applications.show',
        'client-area.documents.index',
        'client-area.profile.show',
        'client-area.threads.index',
        'client-area.threads.show',
        'client-area.notifications.index',
        'client-area.guide.index',
        'client-area.privacy.show',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $staff = $request->user();
        $clientId = $request->session()->get(self::SESSION_KEY);

        if ($clientId === null || $staff === null || ! $staff->isStaff()) {
            return $next($request);
        }

        $client = Client::query()->find($clientId);

        // Il permesso si ricontrolla a ogni pagina: può essere stato tolto.
        if ($client === null || ! $staff->can('view', $client)) {
            $request->session()->forget(self::SESSION_KEY);
            abort(403, 'Non puoi più vedere l\'area di questa azienda.');
        }

        if (! $request->isMethodSafe() || ! $request->routeIs(self::PAGES)) {
            $message = 'Stai guardando come il cliente: qui non puoi fare modifiche né aprire file.';
            abort_unless($request->isMethodSafe() && ! $request->expectsJson(), 403, $message);

            // Un link cliccato per guardare: si spiega, invece di una pagina di errore.
            return redirect()->route('client-area.index')->with('error', $message);
        }

        $viewer = $this->viewerFor($client);
        $this->share($client, $viewer);
        $request->attributes->set(self::SESSION_KEY, $client->id);
        $request->setUserResolver(fn (): User => $viewer);
        DB::beginTransaction();

        try {
            return $next($request);
        } finally {
            DB::rollBack();
            $request->setUserResolver(fn (): User => $staff);
        }
    }

    public static function isActive(Request $request): bool
    {
        return $request->attributes->has(self::SESSION_KEY);
    }

    private function viewerFor(Client $client): User
    {
        $viewer = new User;
        $viewer->forceFill([
            'id' => 0,
            'tenant_id' => $client->tenant_id,
            'name' => 'Vista dello studio',
            'email' => '',
            'role' => UserRole::Client,
            'client_id' => $client->id,
        ]);
        $viewer->setRelation('client', $client);

        return $viewer;
    }

    private function share(Client $client, User $viewer): void
    {
        Inertia::share([
            'clientPreview' => ['company_name' => $client->company_name],
            'auth' => [
                'user' => [
                    'id' => 0, 'name' => $viewer->name, 'email' => '', 'role' => UserRole::Client->value, 'role_label' => UserRole::Client->label(),
                    'client_id' => $client->id, 'client_sub_role' => null, 'must_change_password' => false,
                    'email_digest_enabled' => false, 'google_workspace_connected' => false,
                ],
                'can' => [
                    'manage' => false, 'administer' => false, 'supervise' => false, 'is_viewer' => false,
                    'is_client' => true, 'export_bulk' => false, 'signatures_module' => false,
                ],
            ],
            'unreadNotifications' => 0,
            'myOpenAlerts' => 0,
            'companies' => [],
            'clientAssistantEnabled' => false,
        ]);
    }
}
