<?php

namespace App\Http\Controllers\ClientArea;

use App\Http\Controllers\Controller;
use App\Http\Resources\ClientArea\NotificationResource;
use App\Models\ClientNotification;
use App\Services\Notifications\ClientNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Centro notifiche dell'Area Cliente.
 *
 * Le notifiche non si cancellano: si leggono. Una notifica eliminata porta via
 * la traccia di quando il cliente è stato avvisato, e «non me l'avete mai
 * detto» è esattamente la discussione che questa pagina deve poter chiudere.
 */
class NotificationController extends Controller
{
    public function __construct(private readonly ClientNotifier $notifier) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        $notifications = ClientNotification::query()
            ->forUser($user)
            ->orderByDesc('created_at')
            ->limit(200)
            ->get()
            // Le non lette e quelle che chiedono qualcosa in cima.
            ->sortByDesc(fn (ClientNotification $n): int => ($n->isUnread() ? 2 : 0)
                + ($n->type->requiresAction() ? 1 : 0))
            ->values();

        return Inertia::render('ClientArea/Notifications', [
            'companyName' => $user->client->company_name ?? null,
            'notifications' => NotificationResource::collection($notifications)->resolve(),
            'emailDigestEnabled' => (bool) $user->email_digest_enabled,
            'grantNoticesEnabled' => (bool) $user->grant_notices_enabled,
        ]);
    }

    /**
     * Apre una notifica: la segna letta e porta dove serve.
     *
     * Il redirect lo decide il server dalla rotta salvata, non il client da un
     * URL nel payload: un URL deciso dal browser è un redirect aperto.
     */
    public function open(Request $request, int $notification): RedirectResponse
    {
        $user = $request->user();

        // Filtro nella query: la notifica di un altro non esiste.
        $model = ClientNotification::query()
            ->forAllCompaniesOf($user)
            ->whereKey($notification)
            ->firstOrFail();

        // È dell'altra azienda che segue: ci si sposta, o la pratica a cui
        // porta risulterebbe inesistente.
        if ((int) $model->client_id !== (int) $user->client_id) {
            $user->switchToCompany((int) $model->client_id);
        }

        $this->notifier->markRead($user, $model->id);

        return redirect()->to($model->actionUrl() ?? route('client-area.index'));
    }

    public function markAllRead(Request $request): RedirectResponse
    {
        $count = $this->notifier->markAllRead($request->user());

        return back()->with(
            'success',
            $count === 0
                ? 'Non c\'era niente da segnare come letto.'
                : sprintf('Segnate come lette: %d.', $count)
        );
    }

    /**
     * Attiva o disattiva il riepilogo email.
     *
     * È l'unica email automatica che il cliente riceve, quindi la preferenza è
     * una sola: la voglio o non la voglio. Un pannello con una casella per
     * tipo di evento darebbe l'illusione del controllo su un canale che ne ha
     * uno solo.
     */
    public function updateDigestPreference(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email_digest_enabled' => ['required', 'boolean'],
        ]);

        $request->user()->update([
            'email_digest_enabled' => $validated['email_digest_enabled'],
        ]);

        return back()->with(
            'success',
            $validated['email_digest_enabled']
                ? 'Riceverete il riepilogo giornaliero, quando c\'è qualcosa da dire.'
                : 'Riepilogo disattivato. Le notifiche restano qui in piattaforma.'
        );
    }

    /** Attiva o disattiva gli avvisi sui nuovi bandi, per la sola persona che lo chiede. */
    public function updateGrantPreference(Request $request): RedirectResponse
    {
        $enabled = (bool) $request->validate(['grant_notices_enabled' => ['required', 'boolean']])['grant_notices_enabled'];

        $request->user()->update(['grant_notices_enabled' => $enabled]);

        return back()->with('success', $enabled
            ? 'Vi avviseremo quando troviamo un bando adatto.'
            : 'Non riceverete più avvisi sui nuovi bandi. Quelli già segnalati restano nella home.');
    }
}
