<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Models\Client;
use App\Models\DocumentIntake;
use App\Models\DocumentIntakeFile;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\User;
use App\Rules\AvailableDocumentType;
use App\Rules\FourDigitYear;
use App\Services\Audit\AuditLogger;
use App\Services\Documents\Import\DocumentFolderImporter;
use App\Services\Documents\Intake\DocumentIntakeService;
use App\Services\Documents\Intake\DocumentRecognizer;
use App\Services\Documents\Intake\DriveFolderLister;
use App\Services\Documents\Intake\IntakeAiReader;
use App\Services\Documents\Intake\IntakeFiling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Documenti da riconoscere»: file portati in blocco, con la proposta di dove
 * vanno. In archivio ci entrano solo quando una persona conferma.
 */
class DocumentIntakeController extends Controller
{
    private const PER_PAGE = 25;

    private const TABS = [
        'da_riconoscere' => [DocumentIntakeFile::UNSURE],
        'pronti' => [DocumentIntakeFile::READY],
        'non_letti' => [DocumentIntakeFile::FAILED, DocumentIntakeFile::EXCLUDED],
        'fatti' => [DocumentIntakeFile::CONFIRMED, DocumentIntakeFile::DISCARDED],
    ];

    public function __construct(
        private readonly DocumentIntakeService $intakes,
        private readonly IntakeFiling $filing,
        private readonly DocumentRecognizer $recognizer,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $application = GrantApplication::query()->visibleTo($user)->with('client:id,company_name')->find((int) $request->query('pratica'));

        return Inertia::render('DocumentIntakes/Index', [
            'intakes' => DocumentIntake::query()->visibleTo($user)
                ->with(['creator:id,name', 'client:id,company_name', 'application:id,code'])
                ->withCount($this->counts())
                ->latest('id')->limit(100)->get()
                ->map(fn (DocumentIntake $intake): array => $this->intake($intake))->all(),
            'clients' => $this->clients($user),
            'application' => $application === null ? null : [
                'id' => $application->id, 'code' => $application->code, 'client_name' => $application->client?->company_name,
            ],
            'upload' => $this->uploadLimits(),
        ]);
    }

    /** Un lotto nuovo: vuoto per i file da caricare, già in cammino per una cartella del Drive. */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'folder' => ['nullable', 'string', 'max:500'],
            'client_id' => ['nullable', 'integer'],
            'grant_application_id' => ['nullable', 'integer'],
        ]);
        $client = isset($data['client_id']) ? Client::query()->visibleTo($user)->findOrFail($data['client_id']) : null;
        $application = isset($data['grant_application_id'])
            ? GrantApplication::query()->visibleTo($user)->findOrFail($data['grant_application_id'])
            : null;

        if ($request->expectsJson()) {
            return response()->json(['id' => $this->intakes->openUpload($user, $client, $application)->id]);
        }

        $folder = DriveFolderLister::folderId((string) ($data['folder'] ?? ''));

        if ($folder === null) {
            return back()->withErrors(['folder' => 'Incolla il link della cartella del Drive.']);
        }

        try {
            $intake = $this->intakes->openDrive($user, $folder, $client, $application);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['folder' => $exception->getMessage()]);
        }

        return redirect()->route('document-intakes.show', $intake);
    }

    public function show(Request $request, DocumentIntake $documentIntake, IntakeAiReader $reader): Response
    {
        $user = $this->authorizeIntake($request, $documentIntake);
        $documentIntake->load(['creator:id,name', 'client:id,company_name', 'application:id,code'])->loadCount($this->counts());
        $summary = $this->intake($documentIntake);

        $tab = (string) $request->query('elenco');
        $tab = isset(self::TABS[$tab]) ? $tab : ($summary['counts']['da_riconoscere'] > 0 || $summary['counts']['pronti'] === 0 ? 'da_riconoscere' : 'pronti');

        $files = $documentIntake->files()->visibleTo($user)
            // Appena corretto cambia elenco: resta qui finché la persona lo ha davanti.
            ->where(fn (Builder $query) => $query->whereIn('status', self::TABS[$tab])
                ->when(session('kept_file'), fn (Builder $query, int $id) => $query->orWhere(fn (Builder $query) => $query->whereKey($id)->open())))
            ->with(['client:id,company_name', 'documentType', 'applicationDocument.application:id,code'])
            ->orderBy('folder_path')->orderBy('filename')->orderBy('id')
            ->paginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('DocumentIntakes/Show', [
            'intake' => $summary,
            'tab' => $tab,
            'files' => $files->through(fn (DocumentIntakeFile $file): array => $this->file($file, $user)),
            'ai' => $reader->estimate($documentIntake, $user),
            'clients' => $this->clients($user),
            'types' => DocumentType::query()->active()->orderBy('name')->get()->map(fn (DocumentType $type): array => [
                'id' => $type->id,
                'name' => $type->name,
                'date_needed' => $type->dateNeeded(),
                'requires_year' => $type->requires_year,
            ])->all(),
            'upload' => $this->uploadLimits(),
        ]);
    }

    /** Un file per volta: un caricamento lungo che si ferma riprende da dov'era. */
    public function upload(Request $request, DocumentIntake $documentIntake): JsonResponse
    {
        $this->authorizeIntake($request, $documentIntake);
        abort_unless($documentIntake->source === DocumentIntake::SOURCE_UPLOAD, 422);

        $request->validate([
            'file' => ['required', 'file', 'max:'.(int) ($this->intakes->maxBytes() / 1024)],
            'folder' => ['nullable', 'string', 'max:1000'],
        ], [
            'file.max' => 'Il file è troppo grande.',
            'file.uploaded' => 'Il file non è arrivato: forse è troppo grande.',
        ]);

        return response()->json(['added' => $this->intakes->addUpload($documentIntake, $request->file('file'), $request->input('folder'))]);
    }

    public function start(Request $request, DocumentIntake $documentIntake): RedirectResponse
    {
        $this->authorizeIntake($request, $documentIntake);

        $started = $this->intakes->start($documentIntake, relist: $documentIntake->source === DocumentIntake::SOURCE_DRIVE);

        return redirect()->route('document-intakes.show', $documentIntake)->with(
            $started ? 'success' : 'error',
            $started ? 'Sto leggendo i file: la pagina si aggiorna da sola.' : 'È già in corso: aspetta che finisca.'
        );
    }

    public function view(Request $request, DocumentIntake $documentIntake, DocumentIntakeFile $file, AuditLogger $audit): StreamedResponse
    {
        $user = $this->authorizeIntake($request, $documentIntake);
        $this->authorizeFile($documentIntake, $file, $user);
        abort_unless($this->canOpen($file, $user), 403);

        $disk = Storage::disk((string) $file->disk);
        abort_unless($file->path !== null && $disk->exists($file->path), 404);
        $audit->logDocument(AuditAction::DocumentDownloaded, $file, $file->filename, $file->client_id, $user);
        $request->session()->put("intake_opened.{$file->id}", true);

        // Si apre nel browser solo quello che non può eseguire niente.
        $inline = in_array($file->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true);

        return $disk->response($file->path, $file->filename, [
            'Content-Type' => $inline ? (string) $file->mime_type : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ], $inline ? 'inline' : 'attachment');
    }

    public function update(Request $request, DocumentIntake $documentIntake, DocumentIntakeFile $file): RedirectResponse
    {
        $user = $this->authorizeIntake($request, $documentIntake);
        $this->authorizeFile($documentIntake, $file, $user);

        $data = $request->validate([
            'client_id' => ['sometimes', 'nullable', 'integer'],
            'document_type_id' => ['sometimes', 'nullable', 'integer', new AvailableDocumentType],
            'grant_application_document_id' => ['sometimes', 'nullable', 'integer'],
            'document_date' => ['sometimes', 'nullable', 'date', 'before_or_equal:today', new FourDigitYear],
            'expires_at' => ['sometimes', 'nullable', 'date', new FourDigitYear],
            'has_no_expiry' => ['sometimes', 'boolean'],
            'reference_year' => ['sometimes', 'nullable', 'integer', 'min:1900', 'max:2100'],
            'confirm' => ['sometimes', 'boolean'],
        ], [], ['document_date' => 'data del documento', 'expires_at' => 'data di scadenza', 'reference_year' => 'anno']);
        $confirm = (bool) ($data['confirm'] ?? false);
        unset($data['confirm']);
        $this->assertVisibleClient($data, $user);

        try {
            $this->filing->correct($file, $data);
            $note = $confirm ? $this->filing->confirm($file, $user) : null;
        } catch (RuntimeException $exception) {
            return back()->with('error', "«{$file->filename}»: ".lcfirst($exception->getMessage()));
        }

        $this->filing->done($documentIntake->tenant_id);

        return $confirm
            ? back()->with('success', "«{$file->filename}» confermato".($note === null ? '.' : ": {$note}."))
            : back()->with('kept_file', $file->id);
    }

    /** Azienda o tipo uguali per tutti i file scelti. */
    public function assign(Request $request, DocumentIntake $documentIntake): RedirectResponse
    {
        $user = $this->authorizeIntake($request, $documentIntake);
        $data = $request->validate([
            ...$this->idRules(),
            'client_id' => ['nullable', 'integer', 'required_without:document_type_id'],
            'document_type_id' => ['nullable', 'integer', new AvailableDocumentType],
        ]);
        $changes = array_filter(array_intersect_key($data, array_flip(['client_id', 'document_type_id'])));
        $this->assertVisibleClient($changes, $user);

        return $this->each($documentIntake, $user, $data['ids'], function (DocumentIntakeFile $file) use ($changes): ?string {
            $this->filing->correct($file, $changes);

            return null;
        }, 'aggiornato', 'aggiornati');
    }

    public function confirm(Request $request, DocumentIntake $documentIntake): RedirectResponse
    {
        $user = $this->authorizeIntake($request, $documentIntake);
        $data = $request->validate($this->idRules());

        return $this->each($documentIntake, $user, $data['ids'],
            fn (DocumentIntakeFile $file): ?string => $this->filing->confirm($file, $user), 'confermato', 'confermati');
    }

    public function discard(Request $request, DocumentIntake $documentIntake): RedirectResponse
    {
        $user = $this->authorizeIntake($request, $documentIntake);
        $data = $request->validate($this->idRules());

        return $this->each($documentIntake, $user, $data['ids'], function (DocumentIntakeFile $file) use ($user): ?string {
            $this->filing->discard($file, $user);

            return null;
        }, 'scartato', 'scartati');
    }

    public function readWithAi(Request $request, DocumentIntake $documentIntake, IntakeAiReader $reader): RedirectResponse
    {
        $user = $this->authorizeIntake($request, $documentIntake);
        $count = $reader->start($documentIntake, $user);

        return $count > 0
            ? back()->with('success', $count === 1 ? 'Lettura di un file avviata.' : "Lettura di {$count} file avviata.")
            : back()->with('error', 'Non c\'è niente da leggere con l\'AI.');
    }

    /** Una scansione non riconosciuta: va intera, quindi prima la si apre. */
    public function readOneWithAi(Request $request, DocumentIntake $documentIntake, DocumentIntakeFile $file, IntakeAiReader $reader): RedirectResponse
    {
        $user = $this->authorizeIntake($request, $documentIntake);
        $this->authorizeFile($documentIntake, $file, $user);

        if ($request->session()->get("intake_opened.{$file->id}") !== true) {
            return back()->with('error', "Prima apri «{$file->filename}» e controlla che non sia un documento riservato.");
        }

        return $reader->startOne($documentIntake, $file, $user)
            ? back()->with('success', "Lettura di «{$file->filename}» avviata.")
            : back()->with('error', "«{$file->filename}» non si può mandare all'AI.");
    }

    public function destroy(Request $request, DocumentIntake $documentIntake): RedirectResponse
    {
        $user = $this->authorizeIntake($request, $documentIntake);

        try {
            $this->intakes->remove($documentIntake, $user);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()->route('document-intakes.index')->with('success', 'Gruppo di file eliminato.');
    }

    // ------------------------------------------------------------------

    /**
     * Uno alla volta: un file che non va non ferma gli altri, e si dice perché.
     *
     * @param  list<int>  $ids
     * @param  callable(DocumentIntakeFile): ?string  $work
     */
    private function each(DocumentIntake $intake, User $user, array $ids, callable $work, string $one, string $many): RedirectResponse
    {
        // Dal più vecchio: fra due visure, corrente resta l'ultima.
        $files = $intake->files()->visibleTo($user)->whereKey($ids)->orderBy('document_date')->orderBy('id')->get();
        $done = 0;
        $notes = [];
        $problems = [];

        foreach ($files as $file) {
            try {
                $note = $work($file);
                $done++;

                if ($note !== null) {
                    $notes[] = "«{$file->filename}» {$note}";
                }
            } catch (RuntimeException $exception) {
                $problems[] = "«{$file->filename}»: ".lcfirst(rtrim($exception->getMessage(), '.'));
            }
        }

        $this->filing->done($intake->tenant_id);
        $response = back();

        if ($done > 0) {
            $response->with('success', ($done === 1 ? "Un file {$one}" : "{$done} file {$many}").$this->list($notes).'.');
        }

        return $problems === [] ? $response : $response->with('error', 'Non riusciti: '.ltrim($this->list($problems), '. ').'.');
    }

    /** @param  list<string>  $lines */
    private function list(array $lines): string
    {
        $more = count($lines) - 5;

        return $lines === [] ? '' : '. '.implode('; ', array_slice($lines, 0, 5)).($more > 0 ? "; e altri {$more}" : '');
    }

    /** @return array<string, mixed> */
    private function idRules(): array
    {
        return ['ids' => ['required', 'array', 'min:1', 'max:'.self::PER_PAGE], 'ids.*' => ['integer']];
    }

    /** @return array<string, mixed> */
    private function intake(DocumentIntake $intake): array
    {
        $counts = [];

        foreach ([...array_keys(self::TABS), 'in_coda', 'da_riprendere'] as $key) {
            $counts[$key] = (int) $intake->getAttribute($key.'_count');
        }

        return [
            'id' => $intake->id,
            'source' => $intake->source,
            'label' => $intake->label,
            'folder_url' => $intake->drive_folder_id === null ? null : 'https://drive.google.com/drive/folders/'.$intake->drive_folder_id,
            'client_name' => $intake->client?->company_name,
            'application' => $intake->application?->only(['id', 'code']),
            'created_by' => $intake->creator?->name,
            'created_at' => $intake->created_at?->toDateTimeString(),
            'error' => $intake->error,
            'problems' => $intake->problems ?? [],
            'running' => $intake->isRunning(),
            'can_resume' => ! $intake->isRunning()
                && ($intake->isInterrupted() || $counts['in_coda'] > 0 || $counts['da_riprendere'] > 0),
            'counts' => $counts,
        ];
    }

    /** @return array<string, mixed> */
    private function file(DocumentIntakeFile $file, User $user): array
    {
        return [
            'id' => $file->id,
            'filename' => $file->filename,
            'folder_path' => $file->folder_path,
            'status' => $file->status,
            'error' => $file->error,
            'flags' => $file->flags ?? [],
            'reasons' => $file->reasons ?? [],
            'missing' => $file->isOpen() ? $file->missing() : [],
            'client_id' => $file->client_id,
            'client_name' => $file->client?->company_name,
            'document_type_id' => $file->document_type_id,
            'type_name' => $file->documentType?->name,
            'grant_application_document_id' => $file->grant_application_document_id,
            // Solo se il collegamento c'è davvero: la proposta da sola non basta.
            'practice_code' => $file->client_document_id !== null
                && $file->applicationDocument?->client_document_id === $file->client_document_id
                ? $file->applicationDocument->application?->code : null,
            'document_date' => $file->document_date?->toDateString(),
            'expires_at' => $file->expires_at?->toDateString(),
            'has_no_expiry' => $file->has_no_expiry,
            'reference_year' => $file->reference_year,
            'reading' => in_array($file->ai_status, [DocumentIntakeFile::AI_QUEUED, DocumentIntakeFile::AI_RUNNING], true),
            'can_open' => $file->path !== null && $this->canOpen($file, $user),
            'rows' => ! $file->isOpen() || $file->client_id === null ? [] : $this->recognizer->openRows($file->client_id)
                ->where('document_type_id', $file->document_type_id)
                ->map(fn (GrantApplicationDocument $row): array => [
                    'id' => $row->id,
                    'label' => implode(' · ', array_filter([
                        $row->application?->code,
                        $row->phase->label().($row->phase_number > 1 ? ' '.$row->phase_number : ''),
                        $row->title ?? $row->documentType?->name,
                    ])),
                ])->values()->all(),
        ];
    }

    /** Un file di un'azienda che la persona non segue lo apre solo chi vede tutto. */
    private function canOpen(DocumentIntakeFile $file, User $user): bool
    {
        return ! $file->hasFlag(DocumentIntakeFile::FLAG_NOT_ASSIGNED) || $user->visibleClientIds() === null;
    }

    /** @return array<int|string, mixed> */
    private function counts(): array
    {
        $counts = [];

        foreach ([...self::TABS, 'in_coda' => [DocumentIntakeFile::QUEUED], 'da_riprendere' => [DocumentIntakeFile::FAILED]] as $name => $statuses) {
            $counts["files as {$name}_count"] = fn (Builder $query) => $query->whereIn('status', $statuses);
        }

        return $counts;
    }

    /** @return Collection<int, Client> */
    private function clients(User $user): Collection
    {
        return Client::query()->visibleTo($user)->orderBy('company_name')->get(['id', 'company_name']);
    }

    /** @return array{max_mb: int, extensions: list<string>} */
    private function uploadLimits(): array
    {
        return ['max_mb' => intdiv($this->intakes->maxBytes(), 1048576), 'extensions' => DocumentFolderImporter::ESTENSIONI];
    }

    /** @param  array<string, mixed>  $data */
    private function assertVisibleClient(array $data, User $user): void
    {
        if (($data['client_id'] ?? null) !== null) {
            Gate::forUser($user)->authorize('update', Client::query()->visibleTo($user)->findOrFail($data['client_id']));
        }
    }

    private function authorizeIntake(Request $request, DocumentIntake $intake): User
    {
        $user = $this->user($request);
        abort_unless(DocumentIntake::query()->visibleTo($user)->whereKey($intake->id)->exists(), 404);

        return $user;
    }

    private function authorizeFile(DocumentIntake $intake, DocumentIntakeFile $file, User $user): void
    {
        abort_unless($intake->files()->visibleTo($user)->whereKey($file->id)->exists(), 404);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->canWrite(), 403);

        return $user;
    }
}
