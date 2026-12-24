<?php

namespace App\Http\Controllers;

use App\Models\GrantProgram;
use App\Services\Grants\GrantPhaseConversion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Anteprima e applicazione della conversione ai documenti per fase.
 *
 * Riguarda sempre e solo lo studio di chi la apre, anche per il superadmin.
 */
class GrantPhaseConversionController extends Controller
{
    public function __construct(private readonly GrantPhaseConversion $conversion) {}

    public function show(Request $request): Response
    {
        Gate::authorize('create', GrantProgram::class);

        return Inertia::render('Grants/Programs/PhaseConversion', [
            'preview' => $this->conversion->preview((string) $request->user()->tenant_id),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', GrantProgram::class);

        $data = $request->validate(['token' => ['required', 'string', 'size:64']]);

        try {
            $this->conversion->apply((string) $request->user()->tenant_id, $data['token'], $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()->route('grant-programs.index')
            ->with('success', 'Documenti convertiti. Quelli incerti restano segnati «da rivedere» nel bando o nella pratica.');
    }
}
