<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Models\GrantApplication;
use App\Models\GrantCommunication;
use App\Models\GrantCommunicationFile;
use App\Models\IntegrationRequest;
use App\Rules\FourDigitYear;
use App\Services\Audit\AuditLogger;
use App\Services\Documents\Contracts\FileScanner;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Il registro di comunicazioni e PEC di una pratica.
 *
 * Non spedisce niente: tiene traccia. Le richieste di integrazione restano nel
 * dossier, dove si lavorano, e qui compaiono in sola lettura.
 */
class GrantCommunicationController extends Controller
{
    public function __construct(
        private readonly FileScanner $scanner,
        private readonly AuditLogger $audit,
    ) {}

    public function index(GrantApplication $grantApplication): Response
    {
        Gate::authorize('view', $grantApplication);

        $grantApplication->load(['client:id,company_name', 'program:id,name']);

        return Inertia::render('Grants/Communications/Index', [
            'application' => [
                'id' => $grantApplication->id,
                'code' => $grantApplication->code,
                'client_name' => $grantApplication->client?->company_name,
                'program_name' => $grantApplication->program?->name,
                'status_label' => $grantApplication->status->label(),
            ],
            'communications' => $grantApplication->communications()->with(['files', 'creator:id,name'])->get()
                ->map(fn (GrantCommunication $row): array => [
                    ...$row->only(['id', 'direction', 'channel', 'counterpart', 'subject', 'protocol_number', 'notes']),
                    'direction_label' => GrantCommunication::DIRECTIONS[$row->direction] ?? $row->direction,
                    'channel_label' => GrantCommunication::CHANNELS[$row->channel] ?? $row->channel,
                    'communicated_at' => $row->communicated_at->toDateString(),
                    'reply_due_at' => $row->reply_due_at?->toDateString(),
                    'replied_at' => $row->replied_at?->toDateString(),
                    'is_overdue' => $row->replied_at === null && $row->reply_due_at?->isBefore(today()) === true,
                    'creator_name' => $row->creator?->name,
                    'files' => $row->files->map(fn (GrantCommunicationFile $file): array => ['id' => $file->id, 'name' => $file->original_filename])->all(),
                ])->all(),
            'integrations' => IntegrationRequest::query()->where('grant_application_id', $grantApplication->id)
                ->orderByDesc('received_at')->get()
                ->map(fn (IntegrationRequest $row): array => [
                    'id' => $row->id,
                    'subject' => $row->subject,
                    'received_at' => $row->received_at->toDateString(),
                    'due_date' => $row->due_date?->toDateString(),
                    'status_label' => $row->statusLabel(),
                ])->all(),
            'directions' => GrantCommunication::DIRECTIONS,
            'channels' => GrantCommunication::CHANNELS,
            'can' => ['manage' => Gate::allows('update', $grantApplication)],
        ]);
    }

    public function store(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $data = $this->validated($request);
        $this->save($request, $grantApplication, fn (): GrantCommunication => $grantApplication->communications()->create([
            ...Arr::except($data, ['files']),
            'tenant_id' => $grantApplication->tenant_id,
            'created_by' => $request->user()?->id,
        ]));

        return back()->with('success', 'Comunicazione registrata.');
    }

    public function update(Request $request, GrantApplication $grantApplication, GrantCommunication $communication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $data = $this->validated($request);
        $this->save($request, $grantApplication, function () use ($communication, $data): GrantCommunication {
            $communication->update(Arr::except($data, ['files']));

            return $communication;
        });

        return back()->with('success', 'Comunicazione aggiornata.');
    }

    public function replied(GrantApplication $grantApplication, GrantCommunication $communication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $communication->update(['replied_at' => $communication->replied_at === null ? today() : null]);

        return back()->with('success', $communication->replied_at === null ? 'La risposta è di nuovo da dare.' : 'Risposta segnata come data.');
    }

    /** Cancella davvero, allegati compresi: resta solo la traccia di chi l'ha fatto. */
    public function destroy(Request $request, GrantApplication $grantApplication, GrantCommunication $communication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $files = $communication->files()->get();

        if (! $this->erase($files, fn () => $communication->forceDelete())) {
            return back()->with('error', 'Un allegato non si riesce a cancellare: la comunicazione è rimasta. Riprova.');
        }

        $this->audit->log(
            action: AuditAction::DocumentDeleted,
            subject: $communication,
            meta: ['comunicazione_del' => $communication->communicated_at->toDateString(), 'allegati' => $files->count()],
            actor: $request->user(),
            clientId: (int) $grantApplication->client_id,
        );

        return back()->with('success', 'Comunicazione eliminata.');
    }

    /** Toglie un allegato caricato per errore. */
    public function destroyFile(Request $request, GrantApplication $grantApplication, GrantCommunication $communication, int $file): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $row = $communication->files()->findOrFail($file);

        if (! $this->erase(collect([$row]), fn () => $row->delete())) {
            return back()->with('error', "«{$row->original_filename}» non si riesce a cancellare. Riprova.");
        }

        $this->audit->logDocument(
            action: AuditAction::DocumentDeleted,
            subject: $communication,
            filename: $row->original_filename,
            clientId: (int) $grantApplication->client_id,
            actor: $request->user(),
        );

        return back()->with('success', "Allegato «{$row->original_filename}» eliminato.");
    }

    public function download(Request $request, GrantApplication $grantApplication, GrantCommunication $communication, int $file): StreamedResponse
    {
        Gate::authorize('view', $grantApplication);

        $row = $communication->files()->findOrFail($file);

        $this->audit->logDocument(
            action: AuditAction::DocumentDownloaded,
            subject: $communication,
            filename: $row->original_filename,
            clientId: (int) $grantApplication->client_id,
            actor: $request->user(),
        );

        return Storage::disk($row->disk)->download($row->path, $row->original_filename);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'direction' => ['required', Rule::in(array_keys(GrantCommunication::DIRECTIONS))],
            'channel' => ['required', Rule::in(array_keys(GrantCommunication::CHANNELS))],
            'communicated_at' => ['required', 'date', 'before_or_equal:today', new FourDigitYear],
            'counterpart' => ['nullable', 'string', 'max:255'],
            'subject' => ['required', 'string', 'max:500'],
            'protocol_number' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'reply_due_at' => ['nullable', 'date', 'after_or_equal:communicated_at', new FourDigitYear],
            'files' => ['nullable', 'array', 'max:10'],
            'files.*' => ['file', 'max:'.(int) config('finanza.documents.max_file_size_kb', 20480), 'mimes:pdf,p7m,xml,eml,msg,txt,zip,doc,docx,odt,xls,xlsx,ods,jpg,jpeg,png'],
        ], [
            'communicated_at.required' => 'Indica la data.',
            'subject.required' => 'Scrivi l\'oggetto.',
            'files.max' => 'Al massimo 10 allegati per volta.',
            'files.*.max' => 'Un allegato è troppo grande.',
            'files.*.mimes' => 'Un allegato non è di un tipo ammesso (PDF, P7M, XML, email, ZIP, Office o immagini).',
            'communicated_at.before_or_equal' => 'La data non può essere nel futuro.',
            'reply_due_at.after_or_equal' => 'La risposta non può essere attesa prima della comunicazione.',
        ], [
            'direction' => 'tipo', 'channel' => 'mezzo', 'communicated_at' => 'data', 'subject' => 'oggetto', 'reply_due_at' => 'termine per rispondere', 'files.*' => 'allegato',
        ]);

        foreach ($request->file('files') ?? [] as $file) {
            if ($this->scanner->scan((string) $file->getRealPath())->isInfected()) {
                throw ValidationException::withMessages(['files' => "Il file «{$file->getClientOriginalName()}» risulta infetto: non è stato salvato niente."]);
            }
        }

        return $data;
    }

    /**
     * O si salva tutto o niente: un allegato perso non deve sembrare registrato.
     *
     * @param  Closure(): GrantCommunication  $write
     */
    private function save(Request $request, GrantApplication $application, Closure $write): void
    {
        $disk = (string) config('finanza.documents.disk', 'local');
        $prefix = trim((string) config('finanza.documents.path_prefix', 'private/clients'), '/')."/{$application->client_id}/comunicazioni";
        $stored = [];

        try {
            DB::transaction(function () use ($request, $write, $disk, $prefix, &$stored): void {
                $communication = $write();

                foreach ($request->file('files') ?? [] as $file) {
                    $path = $file->store("{$prefix}/{$communication->id}", ['disk' => $disk]);

                    if (! is_string($path) || $path === '') {
                        throw ValidationException::withMessages(['files' => "«{$file->getClientOriginalName()}» non si riesce a salvare: non è stato registrato niente. Riprova."]);
                    }

                    $stored[] = $path;
                    $communication->files()->create([
                        'disk' => $disk,
                        'path' => $path,
                        'original_filename' => mb_substr($file->getClientOriginalName(), 0, 500),
                        'mime_type' => $file->getMimeType(),
                        'size_bytes' => $file->getSize(),
                    ]);
                }
            });
        } catch (Throwable $exception) {
            Storage::disk($disk)->delete($stored);

            throw $exception;
        }
    }

    /**
     * Righe e file insieme: se un file non si cancella, le righe restano.
     *
     * @param  Collection<int, GrantCommunicationFile>  $files
     */
    private function erase(Collection $files, Closure $deleteRows): bool
    {
        try {
            DB::transaction(function () use ($files, $deleteRows): void {
                $deleteRows();

                foreach ($files as $file) {
                    $disk = Storage::disk($file->disk);

                    if (! $disk->delete($file->path) && $disk->exists($file->path)) {
                        throw new RuntimeException('Allegato non cancellato.');
                    }
                }
            });
        } catch (RuntimeException $exception) {
            report($exception);

            return false;
        }

        return true;
    }
}
