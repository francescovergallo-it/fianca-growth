<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Http\Middleware\PreviewClientArea;
use App\Models\Client;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * «Visualizza come cliente»: chi lavora su un'azienda guarda la sua Area
 * Cliente, senza poter fare niente. Entrata e uscita restano nel registro.
 */
class ClientPreviewController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function start(Request $request, Client $client): RedirectResponse
    {
        $this->authorize('view', $client);

        $request->session()->put(PreviewClientArea::SESSION_KEY, $client->id);
        $this->audit->log(AuditAction::ClientAreaPreviewStarted, $client, ['name' => $client->company_name], $request->user(), $client->id);

        return redirect()->route('client-area.index');
    }

    public function stop(Request $request): RedirectResponse
    {
        $client = Client::query()->find($request->session()->pull(PreviewClientArea::SESSION_KEY));

        if ($client === null || ! $request->user()->can('view', $client)) {
            return redirect()->route('clients.index');
        }

        $this->audit->log(AuditAction::ClientAreaPreviewEnded, $client, ['name' => $client->company_name], $request->user(), $client->id);

        return redirect()->route('clients.show', $client);
    }
}
