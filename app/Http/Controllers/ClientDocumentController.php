<?php

namespace App\Http\Controllers;

use App\Enums\ClientNotice;
use App\Http\Requests\StoreClientDocumentRequest;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Rules\FourDigitYear;
use App\Services\Documents\ClientDocumentService;
use App\Services\Drive\DriveCopyRemover;
use App\Services\Drive\DriveCopyService;
use App\Services\Grants\Documents\ArchiveLinker;
use App\Services\Grants\GrantApplicationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Archivio documentale di un'azienda.
 *
 * Il download NON è un link statico: passa da qui, che verifica la policy e
 * registra l'accesso in `audit_logs` prima di servire il file. In archivio ci
 * sono documenti d'identità e bilanci: sapere chi li ha scaricati e quando è
 * parte del servizio, non un extra.
 */
class ClientDocumentController extends Controller
{
    public function __construct(
        private readonly ClientDocumentService $documents,
        private readonly GrantApplicationService $applications,
        private readonly DriveCopyService $driveCopies,
        private readonly DriveCopyRemover $driveRemovals,
        private readonly ArchiveLinker $archive,
    ) {}

    public function index(Request $request, Client $client): Response
    {
        Gate::authorize('view', $client);
        Gate::authorize('viewAny', ClientDocument::class);

        $documents = ClientDocument::query()
            ->where('client_id', $client->id)
            ->with(['documentType', 'uploader:id,name', 'verifier:id,name', 'driveCopy'])
            ->orderByDesc('is_current')
            ->orderBy('document_type_id')
            ->orderByDesc('version')
            ->get()
            ->map(fn (ClientDocument $document): array => $this->payload($document))
            ->values()
            ->all();

        return Inertia::render('Clients/Documents/Index', [
            'client' => [
                'id' => $client->id,
                'company_name' => $client->company_name,
            ],
            'documents' => $documents,
            'driveRemovals' => $request->user()?->canWrite()
                ? $this->driveRemovals->problems(fn (): bool => true, $client)
                : [],
            'documentTypes' => DocumentType::query()
                ->active()
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'requires_year', 'default_validity_days', 'is_base_document', 'expiry_source'])
                ->map(fn (DocumentType $type): array => [
                    'id' => $type->id,
                    'name' => $type->name,
                    'requires_year' => $type->requires_year,
                    'default_validity_days' => $type->validityDays(),
                    'is_base_document' => $type->is_base_document,

                    /*
                     * Da dove viene la scadenza.
                     *
                     * Serve al form: per un tipo che ha la data stampata sopra
                     * il campo va mostrato e compilato, e la frase «la
                     * scadenza viene calcolata da sola» sarebbe falsa.
                     */
                    'expiry_source' => $type->expiry_source,
                    'expiry_source_label' => $type->expirySourceLabel(),
                    'expires_on_document' => $type->expiresOnDocument(),
                    'per_application' => $type->isPerApplication(),
                ])
                ->all(),
            'expiring' => $this->documents->expiringDocuments($client)
                ->map(fn (ClientDocument $document): array => [
                    'id' => $document->id,
                    'title' => $document->title,
                    'expires_at' => $document->expires_at?->toDateString(),
                    'days_to_expiry' => $document->daysToExpiry(),
                ])->values()->all(),
            'can' => [
                'upload' => Gate::allows('create', Client::class) || $request->user()?->isClientUser(),
                'verify' => $request->user()?->canWrite() ?? false,
            ],
        ]);
    }

    public function store(StoreClientDocumentRequest $request, Client $client): RedirectResponse
    {
        Gate::authorize('view', $client);

        // Chi puo' caricare lo decide StoreClientDocumentRequest::authorize(),
        // che gira prima della validazione.
        $user = $request->user();

        $type = DocumentType::query()->findOrFail($request->validated('document_type_id'));

        try {
            $document = $this->documents->store(
                client: $client,
                type: $type,
                file: $request->file('file'),
                data: $request->validated(),
                actor: $user,
                source: $user->isClientUser()
                    ? ClientDocument::SOURCE_CLIENT
                    : ClientDocument::SOURCE_STAFF,
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $message = 'Documento caricato. Resta «da verificare» finché non lo controlla un operatore.';

        if ($document->scan_status === ClientDocument::SCAN_NOT_RUN) {
            // Dirlo invece di tacerlo: chi legge deve sapere che il file non
            // è stato esaminato da nessuno scanner.
            $message .= ' Nessuna scansione antivirus è configurata su questo ambiente.';
        }

        return back()->with('success', $message);
    }

    /**
     * Serve il file.
     *
     * L'accesso viene registrato PRIMA di inviare il contenuto: se la
     * registrazione fallisse dopo, resterebbe un download non tracciato.
     */
    public function download(
        Request $request,
        Client $client,
        ClientDocument $clientDocument
    ): StreamedResponse {
        Gate::authorize('view', $client);
        Gate::authorize('download', $clientDocument);

        // Difesa in profondità: lo scopeBinding della rotta lo garantisce già,
        // ma un documento di un altro cliente non deve uscire nemmeno se
        // qualcuno cambia le rotte.
        abort_unless((int) $clientDocument->client_id === (int) $client->id, 404);

        $this->documents->recordDownload($clientDocument, $request->user());

        return Storage::disk($clientDocument->disk)
            ->download($clientDocument->path, $clientDocument->original_filename);
    }

    public function verify(Request $request, Client $client, ClientDocument $clientDocument): RedirectResponse
    {
        Gate::authorize('view', $client);
        Gate::authorize('verify', $clientDocument);

        $dates = $request->validate([
            'document_date' => ['nullable', 'date', 'before_or_equal:today', new FourDigitYear],
            'expires_at' => ['nullable', 'date', new FourDigitYear],
            'has_no_expiry' => ['nullable', 'boolean'],
        ], [], ['document_date' => 'data del documento', 'expires_at' => 'data di scadenza']);

        try {
            $verified = $this->documents->verify($clientDocument, $request->user(), $dates);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $this->refreshLinkedApplications($clientDocument);
        $this->archive->adoptNewVersion($verified, $request->user());

        return back()->with('success', 'Documento verificato: ora è utilizzabile sulle pratiche.');
    }

    public function reject(Request $request, Client $client, ClientDocument $clientDocument): RedirectResponse
    {
        Gate::authorize('view', $client);
        Gate::authorize('verify', $clientDocument);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'notice' => ['nullable', ClientNotice::rule()],
        ], [
            'reason.required' => 'Indica il motivo del rifiuto: il cliente lo legge.',
        ]);

        try {
            $this->documents->reject($clientDocument, $validated['reason'], $request->user(), ClientNotice::wantsEmail($validated['notice'] ?? null));
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $this->refreshLinkedApplications($clientDocument);

        return back()->with('success', 'Documento rifiutato. Il cliente vede il motivo che hai scritto.');
    }

    /**
     * Rimette in coda la copia sul Drive.
     */
    public function copyToDrive(Client $client, ClientDocument $clientDocument): RedirectResponse
    {
        Gate::authorize('view', $client);
        Gate::authorize('verify', $clientDocument);
        abort_unless((int) $clientDocument->client_id === (int) $client->id, 404);

        return $this->driveCopies->request($clientDocument) === null
            ? back()->with('error', 'Questo documento non si può copiare sul Drive.')
            : back()->with('success', 'Copia sul Drive richiesta: parte entro qualche minuto.');
    }

    public function destroy(Request $request, Client $client, ClientDocument $clientDocument): RedirectResponse
    {
        Gate::authorize('view', $client);
        Gate::authorize('delete', $clientDocument);

        $this->documents->delete($clientDocument, $request->user());

        return back()->with('success', 'Documento eliminato dall\'archivio.');
    }

    /**
     * Allinea le pratiche che usano questo documento.
     *
     * Verificare o rifiutare un documento cambia lo stato dei requisiti che
     * lo usano: senza questo passaggio, una pratica continuerebbe a mostrare
     * «in verifica» su un documento già verificato.
     */
    private function refreshLinkedApplications(ClientDocument $document): void
    {
        $applications = GrantApplication::query()
            ->whereHas(
                'documents',
                fn ($query) => $query->where('client_document_id', $document->id)
            )
            ->get();

        foreach ($applications as $application) {
            $this->applications->refreshDocumentStatuses($application);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(ClientDocument $document): array
    {
        return [
            'id' => $document->id,
            'title' => $document->title,
            'document_type_id' => $document->document_type_id,
            'document_type_name' => $document->documentType?->name,
            'is_base_document' => $document->documentType->is_base_document ?? false,
            'reference_year' => $document->reference_year,
            'document_date' => $document->document_date?->toDateString(),
            'expires_at' => $document->expires_at?->toDateString(),
            'days_to_expiry' => $document->daysToExpiry(),
            'is_expired' => $document->isExpired(),
            'version' => $document->version,
            'is_current' => $document->is_current,

            // Il nome originale sì, il percorso sul disco no: non serve al
            // frontend e sapere dove stanno i file è un'informazione in più
            // per chi non dovrebbe averla.
            'original_filename' => $document->original_filename,
            'mime_type' => $document->mime_type,
            'size_bytes' => $document->size_bytes,

            'source' => $document->source,
            'uploaded_by_name' => $document->uploader?->name,
            'uploaded_at' => $document->created_at?->toDateTimeString(),

            'verification_status' => $document->verification_status,
            'verification_label' => ClientDocument::verificationOptions()[$document->verification_status]
                ?? $document->verification_status,
            'verification_note' => $document->verification_note,
            'verified_by_name' => $document->verifier?->name,
            'verified_at' => $document->verified_at?->toDateTimeString(),

            'scan_status' => $document->scan_status,
            'scan_result' => $document->scan_result,

            'drive_copy' => $this->driveCopies->describe($document),

            'is_usable' => $document->isUsable(),
            'missing_date' => $document->missingDate(),
            'can_download' => Gate::allows('download', $document),
            'notes' => $document->notes,
        ];
    }
}
