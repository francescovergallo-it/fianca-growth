<?php

namespace App\Http\Controllers;

use App\Enums\GrantPhase;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Rules\AvailableDocumentType;
use App\Services\Grants\Documents\ApplicationDocumentExceptions;
use App\Services\Grants\Documents\ArchiveLinker;
use App\Services\Grants\Documents\DocumentChangeApproval;
use App\Services\Grants\GrantCatalogueService;
use App\Services\Grants\GrantPhaseService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * I documenti in più o in meno rispetto al bando, decisi dalla pratica.
 */
class GrantApplicationDocumentController extends Controller
{
    private const ONLY_HERE = 'application';

    private const WHOLE_PROGRAM = 'program';

    public function __construct(
        private readonly ApplicationDocumentExceptions $exceptions,
        private readonly GrantCatalogueService $catalogue,
        private readonly GrantPhaseService $phases,
        private readonly ArchiveLinker $archive,
    ) {}

    public function store(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $data = $request->validate([
            'document_type_id' => ['required', 'integer', new AvailableDocumentType],
            'phase' => ['required', Rule::in(array_column($this->phases->overview($grantApplication), 'key'))],
            'is_mandatory' => ['required', 'boolean'],
            'client_instructions' => ['nullable', 'string', 'max:2000'],
            'applies_to' => ['required', Rule::in([self::ONLY_HERE, self::WHOLE_PROGRAM])],
        ], [], ['document_type_id' => 'documento', 'phase' => 'fase', 'client_instructions' => 'istruzioni per il cliente']);

        [$phase, $number] = array_pad(explode(':', $data['phase']), 2, '1');
        $type = DocumentType::query()->findOrFail($data['document_type_id']);
        $phase = GrantPhase::from($phase);
        $instructions = filled($data['client_instructions'] ?? null) ? trim($data['client_instructions']) : null;

        $program = $grantApplication->program;

        // Chi può lavorare la pratica non per forza può cambiare il bando di tutti.
        if ($data['applies_to'] === self::WHOLE_PROGRAM) {
            Gate::authorize('update', $program);
        }

        try {
            if ($program === null || $data['applies_to'] === self::ONLY_HERE) {
                $this->exceptions->add($grantApplication, $type, $phase, (int) $number, $request->boolean('is_mandatory'), $instructions, $request->user());

                return back()->with('success', "«{$type->name}» aggiunto solo a questa pratica.");
            }

            $involved = $this->catalogue->addDocument(
                $program, $type, $phase, $request->boolean('is_mandatory'), $instructions, $request->user(), DocumentChangeApproval::fromRequest($request)
            )->involved();
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['document_type_id' => $exception->getMessage()]);
        }

        return back()->with('success', sprintf(
            '«%s» aggiunto al bando e a %s.',
            $type->name,
            $involved === 1 ? 'una pratica' : "{$involved} pratiche"
        ));
    }

    /**
     * Risponde a un documento richiesto con un file che è già in archivio.
     */
    public function link(Request $request, GrantApplication $grantApplication, int $document): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $data = $request->validate(['client_document_id' => ['required', 'integer']], [], ['client_document_id' => 'file']);

        try {
            $row = $this->archive->link($grantApplication, $document, (int) $data['client_document_id'], $request->user());
        } catch (RuntimeException $exception) {
            return $this->refused($exception);
        }

        return back()->with('success', "«{$row->displayTitle()}»: file collegato dall'archivio.");
    }

    public function exclude(Request $request, GrantApplication $grantApplication, int $document): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']], [], ['reason' => 'motivo']);

        try {
            $row = $this->exceptions->exclude($grantApplication, $document, filled($data['reason'] ?? null) ? trim($data['reason']) : null, $request->user());
        } catch (RuntimeException $exception) {
            return $this->refused($exception);
        }

        return back()->with('success', "«{$row->displayTitle()}» non è più richiesto per questo cliente.");
    }

    public function readmit(Request $request, GrantApplication $grantApplication, int $document): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        try {
            $row = $this->exceptions->readmit($grantApplication, $document, $request->user());
        } catch (RuntimeException $exception) {
            return $this->refused($exception);
        }

        return back()->with('success', "«{$row->displayTitle()}» è di nuovo richiesto.");
    }

    private function refused(RuntimeException $exception): RedirectResponse
    {
        // Un documento di un'altra pratica non esiste, per chi lo chiede da qui.
        if ($exception instanceof ModelNotFoundException) {
            throw $exception;
        }

        return back()->with('error', $exception->getMessage());
    }
}
