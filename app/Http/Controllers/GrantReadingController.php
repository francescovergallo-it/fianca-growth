<?php

namespace App\Http\Controllers;

use App\Models\GrantProgram;
use App\Models\GrantProgramDocument;
use App\Models\GrantProgramReading;
use App\Services\Drive\DriveCopyService;
use App\Services\Grants\Documents\DocumentChangeApproval;
use App\Services\Grants\Reading\GrantDocumentStore;
use App\Services\Grants\Reading\GrantFieldCatalog;
use App\Services\Grants\Reading\GrantReadingPlanner;
use App\Services\Grants\Reading\GrantReadingService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Leggi dai documenti»: i file ufficiali di un bando e i dati che contengono,
 * da confermare uno per uno o insieme.
 */
class GrantReadingController extends Controller
{
    /** Il server accetta 32 MB per invio: si resta sotto, il modulo stesso pesa. */
    private const MAX_UPLOAD_MB = 30;

    public function __construct(
        private readonly GrantReadingService $readings,
        private readonly GrantFieldCatalog $fields,
    ) {}

    public function show(GrantProgram $grantProgram, DriveCopyService $drive): Response
    {
        Gate::authorize('view', $grantProgram);

        return Inertia::render('Grants/Programs/Reading', [
            'program' => $grantProgram->only(['id', 'name', 'official_url']),
            'reading' => self::state($grantProgram),
            'groups' => GrantFieldCatalog::GROUPS,
            'fields' => $this->readings->rows($grantProgram),
            'documents' => $grantProgram->officialDocuments()->with('driveCopy')->get()->map(fn (GrantProgramDocument $document): array => [
                'id' => $document->id,
                'title' => $document->label(),
                'kind_label' => GrantProgramDocument::KINDS[$document->kind] ?? $document->kind,
                'is_current' => $document->is_current,
                'source_url' => $document->source_url,
                'acquired_at' => $document->acquired_at->toDateTimeString(),
                'pages' => $document->pages,
                'note' => match (true) {
                    ! $document->isWorthReading() => 'Archiviato, non letto',
                    $document->text_status === GrantProgramDocument::TEXT_SCAN => 'È una scansione: controlla bene i valori',
                    $document->text_status === GrantProgramDocument::TEXT_UNKNOWN => 'Non riesco a verificare i passaggi citati: controllali tu',
                    default => null,
                },
                'drive' => $drive->describe($document),
            ])->all(),
            'kinds' => GrantProgramDocument::KINDS,
            'maxUploadMb' => self::MAX_UPLOAD_MB,
            'can' => ['update' => Gate::allows('update', $grantProgram)],
        ]);
    }

    public function start(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('update', $grantProgram);

        // La cifra è quella stimata dal server e mostrata a chi preme, non una che arriva dalla pagina.
        $cost = $request->boolean('approve') ? $grantProgram->reading()->first()?->estimated_cost : null;

        return $this->readings->start($grantProgram, $request->user(), limit: $cost === null ? null : GrantReadingPlanner::limitFor($cost))
            ? back()->with('success', 'Lettura avviata: scarico i documenti e li leggo. La pagina si aggiorna da sola.')
            : back()->with('error', 'Una lettura è già in corso: aspetta che finisca.');
    }

    public function upload(Request $request, GrantProgram $grantProgram, GrantDocumentStore $store): RedirectResponse
    {
        Gate::authorize('update', $grantProgram);

        $data = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:10', function (string $attribute, mixed $files, Closure $fail): void {
                $bytes = array_sum(array_map(fn (mixed $file): int => $file instanceof UploadedFile ? (int) $file->getSize() : 0, (array) $files));
                if ($bytes > self::MAX_UPLOAD_MB * 1024 * 1024) {
                    $fail('I file insieme superano '.self::MAX_UPLOAD_MB.' MB: caricali in più volte.');
                }
            }],
            'files.*' => ['file', 'mimes:pdf', 'max:25600'],
            'kind' => ['required', Rule::in(array_keys(GrantProgramDocument::KINDS))],
        ], [
            'files.*.mimes' => 'Si caricano solo PDF.',
            'files.*.max' => 'Ogni file può arrivare a 25 MB.',
        ], ['files' => 'documenti', 'kind' => 'tipo di documento']);

        try {
            foreach ($data['files'] as $file) {
                $store->upload($grantProgram, $file, $data['kind'], $request->user());
            }
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return $this->readings->start($grantProgram, $request->user(), download: false)
            ? back()->with('success', 'Documenti caricati: li sto leggendo.')
            : back()->with('success', 'Documenti caricati. C\'è già una lettura in corso: quando finisce premi «Leggi di nuovo».');
    }

    public function document(GrantProgram $grantProgram, GrantProgramDocument $document): StreamedResponse
    {
        Gate::authorize('view', $grantProgram);
        abort_unless($document->grant_program_id === $grantProgram->id, 404);

        $disk = Storage::disk($document->disk);
        abort_unless($disk->exists($document->path), 404);

        // Solo i PDF si aprono nel browser: il resto arriva da fuori e si scarica.
        return $disk->response($document->path, $document->original_filename, [
            'Content-Type' => $document->isPdf() ? 'application/pdf' : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ], $document->isPdf() ? 'inline' : 'attachment');
    }

    public function copyToDrive(GrantProgram $grantProgram, GrantProgramDocument $document, DriveCopyService $drive): RedirectResponse
    {
        Gate::authorize('update', $grantProgram);
        abort_unless($document->grant_program_id === $grantProgram->id, 404);

        return $drive->request($document) !== null
            ? back()->with('success', 'Copia sul Drive avviata.')
            : back()->with('error', 'Il Drive condiviso non è ancora collegato.');
    }

    public function confirm(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('update', $grantProgram);

        $data = $request->validate([
            'field' => ['required', 'string', Rule::in($this->fields->keys())],
            'picked' => ['required', 'array', 'min:1'],
            'picked.*' => ['integer', 'min:0'],
            'new' => ['boolean'],
            'purpose' => ['nullable', 'string', 'max:2000'],
        ], [], ['purpose' => 'per che cosa serve']);

        $this->readings->confirm(
            $grantProgram,
            $data['field'],
            array_map(intval(...), $data['picked']),
            $request->user(),
            $request->boolean('new'),
            DocumentChangeApproval::fromRequest($request),
            $data['purpose'] ?? null,
        );

        return back()->with('success', $this->fields->label($data['field']).': confermato.');
    }

    public function correct(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('update', $grantProgram);

        $data = $request->validate([
            'field' => ['required', 'string', Rule::in($this->fields->keys())],
            'value' => ['required'],
            'purpose' => ['nullable', 'string', 'max:2000'],
        ], [], ['value' => 'valore', 'purpose' => 'per che cosa serve']);

        $this->readings->correct($grantProgram, $data['field'], $data['value'], $request->user(), $data['purpose'] ?? null);

        return back()->with('success', $this->fields->label($data['field']).': corretto.');
    }

    public function keep(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('update', $grantProgram);

        $data = $request->validate(['field' => ['required', 'string', Rule::in($this->fields->keys())]]);
        $this->readings->keepCurrent($grantProgram, $data['field']);

        return back()->with('success', $this->fields->label($data['field']).': resta il valore del bando.');
    }

    public function confirmClear(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('update', $grantProgram);

        ['confirmed' => $confirmed, 'problems' => $problems] = $this->readings->confirmClear($grantProgram, $request->user());
        $message = $confirmed === 1 ? 'Un campo confermato.' : "{$confirmed} campi confermati.";

        return $problems === []
            ? back()->with('success', $message)
            : back()->with('error', $message.' Da guardare: '.implode(' ', $problems));
    }

    /**
     * A che punto è la lettura, per questa pagina e per quella del bando.
     *
     * @return array<string, mixed>|null
     */
    public static function state(GrantProgram $program): ?array
    {
        $reading = $program->reading()->first();

        if (! $reading instanceof GrantProgramReading) {
            return null;
        }

        $running = $reading->isRunning();
        $lost = ! $running && in_array($reading->status, GrantProgramReading::RUNNING, true);
        $toApprove = $reading->status === GrantProgramReading::FAILED && $reading->estimated_cost !== null;
        // Un campo tolto dal catalogo non si vede e non si può confermare: non conta.
        $pending = $program->readFields()->whereIn('field', app(GrantFieldCatalog::class)->keys())
            ->where(fn ($query) => $query->where('status', 'proposto')->orWhereNotNull('new_candidates'))->count();

        return [
            'status' => $lost ? GrantProgramReading::FAILED : $reading->status,
            'label' => match (true) {
                $lost => GrantProgramReading::LABELS[GrantProgramReading::FAILED],
                $toApprove => 'Lettura da autorizzare',
                $reading->status === GrantProgramReading::TO_CONFIRM && $pending === 0 => 'Tutto confermato',
                default => GrantProgramReading::LABELS[$reading->status],
            },
            'step_at' => $running ? $reading->updated_at?->toIso8601String() : null,
            'error' => $lost ? 'La lettura si è fermata prima di finire.' : $reading->error,
            'problems' => $reading->problems ?? [],
            'approve_up_to' => $toApprove && $reading->estimated_cost <= GrantReadingPlanner::HUB_MAX_EUR
                ? GrantReadingPlanner::limitFor($reading->estimated_cost) : null,
            'running' => $running,
            'pending' => $pending,
            'finished_at' => $reading->finished_at?->toDateTimeString(),
        ];
    }
}
