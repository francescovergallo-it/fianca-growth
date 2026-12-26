<?php

namespace App\Http\Controllers;

use App\Enums\GrantApplicationStatus;
use App\Enums\UserRole;
use App\Http\Requests\RegisterPracticesRequest;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\User;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantCatalogueService;
use App\Services\Grants\PracticeSheet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Registra in una volta le pratiche già avviate fuori da Growth.
 */
class PracticeRegistrationController extends Controller
{
    public function __construct(private readonly PracticeSheet $sheet) {}

    public function create(Request $request, GrantCatalogueService $catalogue): Response
    {
        Gate::authorize('create', GrantApplication::class);

        return Inertia::render('Grants/Imports/Register', [
            'clients' => Client::query()->visibleTo($request->user())->orderBy('company_name')->get(['id', 'company_name', 'vat_number']),
            'programs' => $catalogue->selectable(),
            'statuses' => array_map(
                fn (GrantApplicationStatus $status): array => ['value' => $status->value, 'label' => $status->label()],
                GrantApplicationStatus::registrable()
            ),
            'owners' => User::query()->whereIn('role', UserRole::group('write'))->orderBy('name')->get(['id', 'name']),
            'maxRows' => PracticeSheet::MAX_ROWS,
        ]);
    }

    public function template(Request $request): BinaryFileResponse
    {
        Gate::authorize('create', GrantApplication::class);

        $folder = storage_path('app/tmp');
        File::ensureDirectoryExists($folder);
        $path = $folder.'/pratiche-'.Str::uuid()->toString().'.xlsx';
        $this->sheet->writeTemplate($path, $request->user());

        return response()->download($path, 'modello-pratiche-gia-avviate.xlsx')->deleteFileAfterSend();
    }

    /** Legge il foglio e restituisce le righe: non salva niente. */
    public function read(Request $request): JsonResponse
    {
        Gate::authorize('create', GrantApplication::class);

        $request->validate(['file' => ['required', 'file', 'extensions:xlsx,xls,csv', 'max:5120']]);

        try {
            return response()->json($this->sheet->read((string) $request->file('file')->getRealPath(), $request->user()));
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function store(RegisterPracticesRequest $request, GrantApplicationService $applications): RedirectResponse
    {
        Gate::authorize('create', GrantApplication::class);

        $data = $request->validated();

        $registered = DB::transaction(function () use ($data, $applications, $request): array {
            $all = [];

            foreach ($data['rows'] as $row) {
                $all[] = $applications->registerExisting(
                    [...Arr::except($row, ['status', 'another']), 'owner_user_id' => $data['owner_user_id'] ?? null],
                    GrantApplicationStatus::from($row['status']),
                    $request->user(),
                );
            }

            return $all;
        });

        // Una sola: si passa subito ai suoi documenti.
        if (count($registered) === 1) {
            return redirect()->route('grant-applications.dossier.index', ['grantApplication' => $registered[0]->id, 'scheda' => 'import'])
                ->with('success', 'Pratica registrata. Ora carica i suoi documenti.');
        }

        return redirect()->route('grant-applications.imports.overview')
            ->with('success', count($registered).' pratiche registrate. Ora carica i documenti di ognuna.');
    }
}
