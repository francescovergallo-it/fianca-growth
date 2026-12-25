<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Documents\DocumentValidity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Per quanti giorni vale ogni tipo di documento, per lo studio.
 */
class DocumentValidityController extends Controller
{
    public function __construct(private readonly DocumentValidity $validity) {}

    public function index(): Response
    {
        Gate::authorize('manageSettings', User::class);

        $types = DocumentType::query()->active()->orderBy('name')->get();

        return Inertia::render('Settings/DocumentValidity', [
            'types' => $types->filter(fn (DocumentType $type): bool => $type->hasEditableValidity())
                ->map(fn (DocumentType $type): array => [
                    'id' => $type->id,
                    'name' => $type->name,
                    'default_days' => $type->default_validity_days,
                    'days' => $this->validity->daysFor($type),
                ])->values()->all(),
            'others' => $types->reject(fn (DocumentType $type): bool => $type->hasEditableValidity())
                ->map(fn (DocumentType $type): array => [
                    'id' => $type->id,
                    'name' => $type->name,
                    'reason' => $type->expiresOnDocument() ? 'La data è scritta sul documento.' : 'Vale per una sola domanda.',
                ])->values()->all(),
            'reminderDays' => $this->validity->reminderDays(),
        ]);
    }

    public function update(Request $request, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('manageSettings', User::class);

        $data = $request->validate([
            'days' => ['required', 'array'],
            'days.*' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ], ['days.*' => 'Scrivi un numero di giorni fra 1 e 3650, oppure lascia vuoto.']);

        $days = [];

        foreach ($data['days'] as $typeId => $value) {
            $days[(int) $typeId] = $value === null ? null : (int) $value;
        }

        $this->validity->save((string) $request->user()->tenant_id, $days);
        $audit->log(AuditAction::SettingsUpdated, null, ['keys' => ['document_type_validities']], $request->user());

        return back()->with('success', 'Validità salvate. Valgono per i documenti caricati da adesso.');
    }
}
