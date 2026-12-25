<?php

namespace App\Http\Controllers\ClientArea;

use App\Http\Controllers\Controller;
use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\GrantApplicationDocument;
use App\Models\SignatureAsset;
use App\Rules\AvailableDocumentType;
use App\Rules\FourDigitYear;
use App\Services\Documents\ClientDocumentService;
use App\Support\UploadRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Documenti, lato cliente: archivio e percorso guidato.
 *
 * Il cliente carica e scarica i propri documenti, ma non li verifica: la
 * verifica è l'atto con cui lo studio si assume la responsabilità che il
 * documento sia quello giusto, e non può essere un'autocertificazione.
 *
 * Tutto passa dallo stesso `ClientDocumentService` usato dallo staff: la
 * verifica del tipo MIME reale, il limite di dimensione, l'hash e il
 * versionamento sono già lì, e duplicarli qui vorrebbe dire averne due
 * versioni che divergono.
 */
class DocumentController extends Controller
{
    /**
     * I documenti della rendicontazione che l'impresa carica da sé.
     *
     * @var array<int, string>
     */
    private const TIPI_RENDICONTAZIONE = [
        'preventivo', 'accettazione_preventivo', 'conferma_ordine', 'fattura', 'ddt',
        'contabile_bonifico', 'estratto_conto', 'liberatoria_fornitore', 'contratto_leasing',
        'piano_rate', 'perizia_giurata_collegate',
    ];

    public function __construct(private readonly ClientDocumentService $documents) {}

    /**
     * Archivio dell'azienda.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $clientId = (int) $user->client_id;

        $documents = ClientDocument::query()
            ->where('client_id', $clientId)
            // I moduli con timbro e firma restano allo studio: dentro c'è l'immagine.
            ->where('source', '!=', ClientDocument::SOURCE_SIGNED_MODULE)
            ->current()
            ->with('documentType')
            ->orderBy('document_type_id')
            ->get()
            ->map(fn (ClientDocument $document): array => [
                'id' => $document->id,
                'title' => $document->title,
                'type_name' => $document->documentType->name ?? null,
                'reference_year' => $document->reference_year,
                'document_date' => $document->document_date?->toDateString(),
                'expires_at' => $document->expires_at?->toDateString(),
                'days_to_expiry' => $document->daysToExpiry(),
                'is_expired' => $document->isExpired(),
                'status_label' => $this->statusLabel($document),
                'needs_replacement' => $document->isRejected() || $document->isExpired(),
                // Il motivo: senza, il cliente ricarica lo stesso file e
                // nessuno dei due capisce perché.
                'rejection_reason' => match (true) {
                    $document->isRejected() => $document->rejectionReason(),
                    $document->isExpired() => ClientDocument::expiredReason($document->expires_at),
                    default => null,
                },
                'original_filename' => $document->original_filename,
            ])
            ->values()
            ->all();

        /*
         * Timbro e firma: SOLO lo stato, mai l'immagine né un indirizzo.
         * Nessuna chiave porta il file: il payload non può mostrarlo.
         */
        $timbriFirme = (bool) config('fianca.signature_module_enabled', false)
            ? SignatureAsset::query()
                ->where('client_id', $clientId)
                ->whereNull('revoked_at')
                ->get()
                ->map(fn (SignatureAsset $a): array => [
                    'id' => $a->id,
                    'kind' => $a->kind,
                    'kind_label' => $a->kindLabel(),
                    'uploaded_at' => $a->created_at?->toDateString(),
                ])
                ->values()
                ->all()
            : null;

        return Inertia::render('ClientArea/Documents', [
            'signatures' => $timbriFirme,
            'companyName' => $user->client->company_name ?? null,
            'documents' => $documents,
            'uploadRules' => UploadRules::document(),
            /*
             * I documenti di base, più quelli della rendicontazione.
             *
             * Fino al 27/11/2026 l'elenco aveva solo i documenti di base:
             * l'Area Cliente chiedeva all'impresa la contabile o l'estratto
             * conto di un acquisto, e l'archivio non le lasciava caricarli.
             */
            'documentTypes' => DocumentType::query()
                ->active()
                ->where(fn ($q) => $q->where('is_base_document', true)->orWhereIn('code', self::TIPI_RENDICONTAZIONE))
                ->orderBy('sort_order')
                ->get(['id', 'code', 'name', 'requires_year', 'default_validity_days', 'expiry_source', 'description'])
                ->map(fn (DocumentType $type): array => [
                    'id' => $type->id,
                    'code' => $type->code,
                    'name' => $type->name,
                    'requires_year' => $type->requires_year,
                    'validity_days' => $type->validityDays(),
                    'date_needed' => $type->dateNeeded(),
                    'description' => $type->description,
                ])->values()->all(),
        ]);
    }

    /**
     * Caricamento di un documento dall'Area Cliente.
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $client = $user->client;

        abort_if($client === null, 403);

        $maxKb = (int) config('finanza.documents.max_file_size_kb', 20480);

        $validated = $request->validate([
            'document_type_id' => ['required', 'integer', new AvailableDocumentType],
            'file' => ['required', 'file', 'max:'.$maxKb],
            'title' => ['nullable', 'string', 'max:255'],
            'reference_year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
            'document_date' => ['nullable', 'date', 'before_or_equal:today', new FourDigitYear],
            'expires_at' => ['nullable', 'date', new FourDigitYear],
            'has_no_expiry' => ['nullable', 'boolean'],
            // Il requisito di pratica a cui il documento risponde, se il
            // cliente arriva dal percorso guidato.
            'requirement_id' => ['nullable', 'integer'],
        ]);

        $type = DocumentType::query()->findOrFail($validated['document_type_id']);
        $this->assertExpiryIsKnown($type, $validated);

        // Prima di salvare: un file per una fase chiusa non deve entrare.
        $requirement = $this->requirementFor($request, $type);

        try {
            $document = $this->documents->store(
                client: $client,
                type: $type,
                file: $request->file('file'),
                data: $validated,
                actor: $user,
                source: ClientDocument::SOURCE_CLIENT,
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        // `provided` e non `verified`: lo stato verificato lo assegna lo
        // studio, dopo aver guardato il file.
        $requirement?->update([
            'client_document_id' => $document->id,
            'status' => GrantApplicationDocument::STATUS_PROVIDED,
            'delivered_at' => now()->toDateString(),
        ]);

        return back()->with(
            'success',
            'Documento ricevuto. Lo controlliamo noi e vi aggiorniamo: non serve fare altro.'
        );
    }

    /**
     * Un documento che scade non entra senza la data che serve a saperlo.
     *
     * Archiviato senza, risulterebbe valido per sempre: il requisito
     * soddisfatto e la pratica presentata con una visura vecchia. È la stessa
     * regola che vale per lo studio.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertExpiryIsKnown(DocumentType $type, array $data): void
    {
        if (! $type->expires()) {
            return;
        }

        if ($type->expiresOnDocument()) {
            if (blank($data['expires_at'] ?? null) && ! ($data['has_no_expiry'] ?? false)) {
                throw ValidationException::withMessages([
                    'expires_at' => 'Scrivete la scadenza indicata sul documento, oppure segnate che non ne ha una.',
                ]);
            }

            return;
        }

        if (blank($data['document_date'] ?? null)) {
            throw ValidationException::withMessages([
                'document_date' => 'Scrivete la data che trovate sul documento: serve a sapere fino a quando è valido.',
            ]);
        }
    }

    /**
     * Scarica un proprio documento.
     *
     * Come per lo staff, il download passa da qui e viene registrato: il
     * cliente scarica i propri documenti, e sapere chi ha scaricato cosa vale
     * anche per lui.
     */
    public function download(Request $request, int $document): StreamedResponse
    {
        $user = $request->user();

        // Filtro nella query: il documento di un altro cliente non esiste.
        $model = ClientDocument::query()
            ->where('client_id', $user->client_id)
            ->whereKey($document)
            // Un modulo con timbro e firma non si scarica dall'Area Cliente: «non esiste».
            ->where('source', '!=', ClientDocument::SOURCE_SIGNED_MODULE)
            ->firstOrFail();

        $this->documents->recordDownload($model, $user);

        return Storage::disk($model->disk)
            ->download($model->path, $model->original_filename);
    }

    /**
     * Il requisito della pratica a cui il file risponde.
     *
     * Deve essere di una pratica DI QUESTO cliente, in una fase aperta e dello
     * stesso tipo. Per un id manipolato la risposta è sempre la stessa: non
     * deve far capire se quel documento esiste altrove o in una fase futura.
     */
    private function requirementFor(Request $request, DocumentType $type): ?GrantApplicationDocument
    {
        $requirementId = $request->integer('requirement_id');

        if ($requirementId <= 0) {
            return null;
        }

        $requirement = GrantApplicationDocument::query()
            ->whereKey($requirementId)
            ->whereHas(
                'application',
                fn ($query) => $query->where('client_id', $request->user()->client_id)
            )
            ->inOpenPhases()
            ->where(fn ($query) => $query->whereNull('document_type_id')->orWhere('document_type_id', $type->id))
            ->first();

        if ($requirement === null) {
            throw ValidationException::withMessages([
                'file' => 'Questo documento non è fra quelli richiesti adesso. Ricaricate la pagina e riprovate.',
            ]);
        }

        return $requirement;
    }

    private function statusLabel(ClientDocument $document): string
    {
        if ($document->isRejected() || $document->isExpired()) {
            return 'Da sostituire';
        }

        return $document->isVerified() ? 'Accettato' : 'In verifica';
    }
}
