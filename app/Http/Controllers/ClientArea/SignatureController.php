<?php

namespace App\Http\Controllers\ClientArea;

use App\Http\Controllers\Controller;
use App\Models\SignatureAsset;
use App\Services\Signatures\SignatureVault;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Timbro e firma grafica, dal lato dell'impresa.
 *
 * L'impresa li carica e da quel momento NON li rivede: nessuna anteprima,
 * nessuno scaricamento. Vede che ci sono, da quando, e li può revocare — il
 * timbro è suo, e ritirarlo è un suo diritto. Il parere legale chiede proprio
 * questo: dopo il caricamento i dati di firma non sono più visibili né
 * scaricabili dal cliente.
 */
class SignatureController extends Controller
{
    public function __construct(private readonly SignatureVault $vault) {}

    public function store(Request $request): RedirectResponse
    {
        abort_unless($this->vault->enabled(), 404);

        $user = $request->user();
        abort_if($user->client === null, 403);

        $dati = $request->validate([
            'kind' => ['required', Rule::in(array_keys(SignatureAsset::KINDS))],
            'file' => ['required', 'file', 'max:2048'],
        ], [
            'file.required' => 'Scegliete l\'immagine del timbro o della firma.',
        ]);

        try {
            $this->vault->store($user->client, $dati['kind'], $request->file('file'), $user, SignatureAsset::VIA_CLIENT);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Ricevuto e conservato in modo cifrato. Da qui non è più visibile: lo usa solo lo studio, con la vostra delega.');
    }

    public function revoke(Request $request, int $asset): RedirectResponse
    {
        abort_unless($this->vault->enabled(), 404);

        $user = $request->user();

        // Filtro nella query: il timbro di un'altra azienda non esiste.
        $model = SignatureAsset::query()
            ->where('client_id', $user->client_id)
            ->whereKey($asset)
            ->firstOrFail();

        $this->vault->revoke($model, $user, 'Revocato dall\'impresa.');

        return back()->with('success', 'Revocato: lo studio non potrà più usarlo.');
    }
}
