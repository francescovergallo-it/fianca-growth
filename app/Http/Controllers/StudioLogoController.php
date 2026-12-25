<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Documents\LetterheadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Il logo dello studio in testa ai documenti, caricato da chi amministra. */
class StudioLogoController extends Controller
{
    public function __construct(private readonly LetterheadService $letterhead) {}

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('manageSettings', User::class);

        // Niente SVG da qui: può contenere codice e finisce dentro i PDF.
        $request->validate(['logo' => ['required', 'file', 'mimes:png,jpg,jpeg', 'max:2048', 'dimensions:max_width=4000,max_height=4000']]);

        $file = $request->file('logo');
        $this->letterhead->installLogo((string) $request->user()->tenant_id, $file->extension(), (string) $file->get());

        return back()->with('success', 'Logo salvato: compare nei prossimi documenti.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $this->authorize('manageSettings', User::class);

        $this->letterhead->removeLogo((string) $request->user()->tenant_id);

        return back()->with('success', 'Logo tolto.');
    }
}
