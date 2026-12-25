<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Enums\GrantDraftKind;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\GrantApplication;
use App\Models\GrantDraft;
use App\Models\GrantDraftVersion;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Services\Audit\AuditLogger;
use App\Services\Grants\Drafts\GrantDraftService;
use App\Support\DocxWriter;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Le bozze dei documenti di progetto di un bando. Solo per lo studio.
 */
class GrantDraftController extends Controller
{
    private const VERSIONS_SHOWN = 30;

    public function __construct(private readonly GrantDraftService $drafts) {}

    public function index(Request $request, GrantProgram $grantProgram): Response
    {
        Gate::authorize('view', $grantProgram);
        $user = $request->user();

        return Inertia::render('Grants/Programs/Drafts/Index', [
            'program' => $grantProgram->only(['id', 'name']),
            'drafts' => $grantProgram->drafts()->visibleTo($user)->with(['client:id,company_name', 'creator:id,name'])->latest('updated_at')->limit(100)->get()
                ->map(fn (GrantDraft $draft): array => [
                    'id' => $draft->id,
                    'title' => $draft->title,
                    'kind' => $draft->kind->label(),
                    'client' => $draft->client?->company_name,
                    'by' => $draft->creator?->name,
                    'updated_at' => $draft->updated_at?->toIso8601String(),
                    'written' => count(array_filter(array_column($draft->sections, 'body'))),
                    'sections' => count($draft->sections),
                    'open_points' => $draft->openPoints(),
                    'working' => $draft->isWorking(),
                ])->all(),
            'kinds' => GrantDraftKind::options(),
            'applications' => GrantApplication::query()->visibleTo($user)->where('grant_program_id', $grantProgram->id)->with('client:id,company_name')->latest('id')->get()
                ->map(fn (GrantApplication $application): array => [
                    'id' => $application->id, 'label' => ($application->client->company_name ?? 'Azienda').', '.($application->code ?: "pratica {$application->id}"),
                ])->all(),
            'projects' => Project::query()->whereIn('client_id', Client::query()->visibleTo($user)->select('id'))
                ->where(fn ($query) => $query->where('grant_reference_id', $grantProgram->id)
                    ->orWhereIn('id', GrantApplication::query()->visibleTo($user)->where('grant_program_id', $grantProgram->id)->whereNotNull('project_id')->select('project_id')))
                ->with('client:id,company_name')->latest('id')->get()
                ->map(fn (Project $project): array => ['id' => $project->id, 'label' => ($project->client->company_name ?? 'Azienda').', '.$project->name])->all(),
            'preset' => ['application' => $request->integer('pratica') ?: null, 'project' => $request->integer('commessa') ?: null],
            'can' => ['write' => $user->canWrite()],
        ]);
    }

    public function store(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('view', $grantProgram);

        $data = $request->validate([
            'kind' => ['required', Rule::enum(GrantDraftKind::class)],
            'title' => ['required', 'string', 'max:200'],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'application_id' => ['nullable', 'integer', 'prohibits:project_id'],
            'project_id' => ['nullable', 'integer'],
        ], [], ['kind' => 'tipo', 'title' => 'titolo', 'instructions' => 'indicazioni']);

        $user = $request->user();
        $application = isset($data['application_id'])
            ? GrantApplication::query()->visibleTo($user)->where('grant_program_id', $grantProgram->id)->findOrFail($data['application_id'])
            : null;
        $project = isset($data['project_id']) ? Project::query()->findOrFail($data['project_id']) : $application?->project;

        // La commessa collegata alla pratica può essere di un'altra azienda solo per errore: in quel caso resta fuori.
        if ($application !== null && $project?->client_id !== $application->client_id) {
            $project = null;
        }

        if ($project !== null) {
            Gate::authorize('view', $project);
            $linked = $application !== null || $project->grant_reference_id === $grantProgram->id
                || GrantApplication::query()->where('project_id', $project->id)->where('grant_program_id', $grantProgram->id)->exists();
            abort_unless($linked, 404);
        }

        $draft = $this->drafts->create([
            'tenant_id' => $grantProgram->tenant_id,
            'grant_program_id' => $grantProgram->id,
            'client_id' => $application->client_id ?? $project?->client_id,
            'grant_application_id' => $application?->id,
            'project_id' => $project?->id,
            'kind' => $data['kind'],
            'title' => $data['title'],
            'instructions' => $data['instructions'] ?? null,
        ], $user);

        return redirect()->route('grant-programs.drafts.show', [$grantProgram, $draft]);
    }

    public function show(Request $request, GrantProgram $grantProgram, GrantDraft $draft): Response
    {
        $this->authorizeDraft('view', $grantProgram, $draft);
        $user = $request->user();
        $canWrite = $user->can('update', $draft);

        return Inertia::render('Grants/Programs/Drafts/Show', [
            'program' => $grantProgram->only(['id', 'name']),
            'validated' => $grantProgram->validation_state?->isValidated() ?? false,
            'draft' => [
                ...$draft->only(['id', 'title', 'instructions', 'sections', 'revision', 'cost', 'client_id', 'grant_application_id']),
                'kind' => $draft->kind->label(),
                'client' => $draft->client?->company_name,
                'application' => $draft->application === null ? null : ($draft->application->code ?: "Pratica {$draft->application->id}"),
                'document_ids' => $draft->document_ids ?? [],
                'skipped' => $draft->skipped ?? [],
                'working' => $draft->isWorking() ? $draft->ai_task : null,
                'working_since' => $draft->ai_touched_at?->toIso8601String(),
                'error' => $draft->ai_task !== null && ! $draft->isWorking()
                    ? 'La scrittura si è fermata prima di finire. Quello già scritto resta: riprova da lì.' : $draft->ai_error,
                'open_points' => $draft->openPoints(),
            ],
            'companyDocuments' => $canWrite && $draft->client !== null
                ? $this->drafts->companyDocuments($draft->client)->map(fn (ClientDocument $document): array => ['id' => $document->id, 'title' => $document->title, 'type' => $document->documentType?->name])->values()->all()
                : [],
            'maxDocuments' => GrantDraftService::MAX_DOCUMENTS,
            'versions' => $draft->versions()->with('user:id,name')->limit(self::VERSIONS_SHOWN)->get()->map(fn (GrantDraftVersion $version): array => [
                'id' => $version->id, 'number' => $version->number, 'reason' => $version->reason, 'by' => $version->user?->name, 'at' => $version->created_at?->toIso8601String(),
            ])->all(),
            'costs' => $this->drafts->costs($draft),
            'blocked' => $this->drafts->blockedBecause($draft),
            'can' => ['write' => $canWrite, 'delete' => $user->can('delete', $draft)],
        ]);
    }

    public function update(Request $request, GrantProgram $grantProgram, GrantDraft $draft): RedirectResponse
    {
        $this->authorizeDraft('update', $grantProgram, $draft);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'document_ids' => ['array', 'max:'.GrantDraftService::MAX_DOCUMENTS],
            'document_ids.*' => ['integer', 'distinct'],
        ], ['document_ids.max' => 'Si possono usare al massimo '.GrantDraftService::MAX_DOCUMENTS.' documenti dell\'azienda.'],
            ['title' => 'titolo', 'instructions' => 'indicazioni']);

        $allowed = $draft->client === null ? [] : $this->drafts->companyDocuments($draft->client)->pluck('id')->all();
        abort_if(array_diff($data['document_ids'] ?? [], $allowed) !== [], 404);

        $draft->update([...$data, 'instructions' => $data['instructions'] ?? null, 'document_ids' => $data['document_ids'] ?? [], 'updated_by' => $request->user()->id]);

        return back()->with('success', 'Impostazioni salvate.');
    }

    public function outline(Request $request, GrantProgram $grantProgram, GrantDraft $draft): RedirectResponse
    {
        $this->authorizeDraft('update', $grantProgram, $draft);

        $data = $request->validate([
            'revision' => ['required', 'integer'],
            'sections' => ['required', 'array', 'min:1', 'max:'.GrantDraftService::MAX_SECTIONS],
            'sections.*.id' => ['nullable', 'string', 'max:40', 'distinct'],
            'sections.*.heading' => ['required', 'string', 'max:200'],
            'sections.*.guide' => ['nullable', 'string', 'max:1000'],
        ], ['sections.max' => 'Si arriva a '.GrantDraftService::MAX_SECTIONS.' sezioni.', 'sections.min' => 'Serve almeno una sezione.', 'sections.*.heading.required' => 'Ogni sezione ha bisogno di un titolo.']);

        return $this->attempt(fn () => $this->drafts->saveOutline($draft, array_values($data['sections']), $data['revision'], $request->user()), 'Indice salvato.');
    }

    public function section(Request $request, GrantProgram $grantProgram, GrantDraft $draft, string $section): RedirectResponse
    {
        $this->authorizeDraft('update', $grantProgram, $draft);
        abort_unless(in_array($section, array_column($draft->sections, 'id'), true), 404);

        $data = $request->validate(['revision' => ['required', 'integer'], 'body' => ['nullable', 'string', 'max:40000']], [], ['body' => 'testo']);

        return $this->attempt(fn () => $this->drafts->saveSection($draft, $section, (string) ($data['body'] ?? ''), $data['revision'], $request->user()), 'Sezione salvata.');
    }

    public function write(Request $request, GrantProgram $grantProgram, GrantDraft $draft): RedirectResponse
    {
        $this->authorizeDraft('update', $grantProgram, $draft);

        $data = $request->validate([
            'revision' => ['required', 'integer'],
            // Vuoto vuol dire «proponi l'indice».
            'sections' => ['nullable', 'array', 'max:'.GrantDraftService::MAX_SECTIONS],
            'sections.*' => ['string', 'distinct'],
        ]);

        return $this->attempt(fn () => $this->drafts->start($draft, isset($data['sections']) ? array_values($data['sections']) : null, $data['revision'], $request->user()));
    }

    public function restore(Request $request, GrantProgram $grantProgram, GrantDraft $draft, GrantDraftVersion $version): RedirectResponse
    {
        $this->authorizeDraft('update', $grantProgram, $draft);
        abort_unless($version->grant_draft_id === $draft->id, 404);

        $data = $request->validate(['revision' => ['required', 'integer']]);

        return $this->attempt(fn () => $this->drafts->restore($draft, $version, $data['revision'], $request->user()), "Sei tornato alla versione {$version->number}. Quella di prima resta nell'elenco.");
    }

    public function word(Request $request, GrantProgram $grantProgram, GrantDraft $draft, AuditLogger $audit): HttpResponse
    {
        $this->authorizeDraft('view', $grantProgram, $draft);

        $open = $draft->openPoints();
        $notice = 'BOZZA da controllare prima dell\'uso'.($open === 0 ? '' : ', punti da completare o verificare: '.$open);
        // Un titolo senza testo, in Word, sembrerebbe una dimenticanza.
        $sections = array_map(fn (array $section): array => [
            'heading' => $section['heading'],
            'body' => $section['body'] === '' ? '[DA COMPLETARE: sezione ancora da scrivere]' : $section['body'],
        ], $draft->sections);
        $content = DocxWriter::make($draft->title, $sections, $notice);

        $audit->log(AuditAction::ExportGenerated, $draft, ['what' => 'bozza di progetto', 'format' => 'docx'], $request->user(), $draft->client_id);

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', 'BOZZA-'.(Str::slug($draft->title) ?: 'documento').'.docx'),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Request $request, GrantProgram $grantProgram, GrantDraft $draft, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeDraft('delete', $grantProgram, $draft);

        $audit->log(AuditAction::GrantDraftDeleted, $draft, ['title' => $draft->title], $request->user(), $draft->client_id);
        $draft->delete();

        return redirect()->route('grant-programs.drafts', $grantProgram)->with('success', 'Bozza eliminata.');
    }

    private function authorizeDraft(string $ability, GrantProgram $program, GrantDraft $draft): void
    {
        Gate::authorize('view', $program);
        abort_unless($draft->grant_program_id === $program->id, 404);
        Gate::authorize($ability, $draft);
    }

    private function attempt(Closure $action, ?string $done = null): RedirectResponse
    {
        try {
            $action();
        } catch (RuntimeException $exception) {
            // Solo i motivi scritti per le persone: un guasto resta un guasto.
            if ($exception::class !== RuntimeException::class) {
                throw $exception;
            }

            return back()->with('error', $exception->getMessage());
        }

        return $done === null ? back() : back()->with('success', $done);
    }
}
