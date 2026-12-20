<?php

namespace App\Http\Controllers\ClientArea;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Il passaggio da un'azienda all'altra, per chi ne segue più d'una.
 */
class CompanyController extends Controller
{
    public function switch(Request $request): RedirectResponse
    {
        $validated = $request->validate(['client_id' => ['required', 'integer']]);

        $user = $request->user();

        // Un'azienda non sua non esiste: 404, non «vietato».
        abort_unless(in_array((int) $validated['client_id'], $user->companyIds(), true), 404);

        $user->switchToCompany((int) $validated['client_id']);

        // Sempre alla home: la pratica aperta era dell'altra azienda.
        return redirect()->route('client-area.index');
    }
}
