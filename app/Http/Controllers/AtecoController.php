<?php

namespace App\Http\Controllers;

use App\Services\Ateco\AtecoCatalogue;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** L'archivio dei codici ATECO, da consultare per codice o per attività. */
class AtecoController extends Controller
{
    public function __invoke(Request $request, AtecoCatalogue $ateco): Response
    {
        $query = trim((string) ($request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? ''));

        return Inertia::render('Ateco/Index', [
            'query' => $query,
            ...($query === '' ? ['results' => [], 'more' => false] : $ateco->search($query)),
        ]);
    }
}
