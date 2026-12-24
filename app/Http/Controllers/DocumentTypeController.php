<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Models\DocumentType;
use App\Models\GrantProgram;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Aggiunge un tipo di documento che l'elenco non ha.
 *
 * Risponde JSON: si usa dentro il modulo del bando, che non deve perdere
 * quello che è già stato scritto. Il tipo resta allo studio che lo aggiunge.
 */
class DocumentTypeController extends Controller
{
    public function __invoke(Request $request, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('create', GrantProgram::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:150'],
            'is_base_document' => ['required', 'boolean'],
            'default_validity_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ], [], [
            'name' => 'nome del documento',
            'is_base_document' => 'gruppo',
            'default_validity_days' => 'giorni di validità',
        ]);

        $name = Str::squish($data['name']);
        $tenantId = (string) $request->user()->tenant_id;

        $exists = DocumentType::query()
            ->whereIn('tenant_id', [DocumentType::PLATFORM, $tenantId])
            ->whereRaw('LOWER(name) = ?', [Str::lower($name)])
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['name' => 'Questo documento è già nell\'elenco: cercalo per nome.']);
        }

        $base = (bool) $data['is_base_document'];
        $days = $data['default_validity_days'] ?? null;

        $type = DocumentType::query()->create([
            'tenant_id' => $tenantId,
            'code' => 'studio_'.Str::lower((string) Str::ulid()),
            'name' => $name,
            'is_base_document' => $base,
            'default_validity_days' => $days,
            'expiry_source' => $days === null ? DocumentType::EXPIRY_NONE : DocumentType::EXPIRY_FIXED_DAYS,
            // Un documento specifico è uno per pratica: il nuovo non sostituisce il vecchio.
            'is_versioned' => $base,
            'sort_order' => 500,
            'is_active' => true,
        ]);

        $audit->log(AuditAction::DocumentTypeCreated, $type, ['name' => $type->name], $request->user());

        return response()->json($type->option(), 201);
    }
}
