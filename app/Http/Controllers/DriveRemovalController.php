<?php

namespace App\Http\Controllers;

use App\Models\DriveCopy;
use App\Services\Drive\DriveCopyRemover;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

class DriveRemovalController extends Controller
{
    /** Riprova a togliere dal Drive la copia di un file eliminato. */
    public function store(DriveCopy $driveCopy, DriveCopyRemover $remover): RedirectResponse
    {
        $client = $driveCopy->clientWithTrashed();
        abort_if($client === null || $driveCopy->status !== DriveCopy::NOT_REMOVED, 404);
        Gate::authorize('view', $client);

        $remover->withdraw($driveCopy);

        return back()->with('success', 'Rimozione dal Drive richiesta: parte entro qualche minuto.');
    }
}
