<?php

namespace App\Services\Grants;

use App\Models\ClientDocument;
use App\Models\GrantApplication;
use App\Models\User;
use App\Services\Ai\Exceptions\AiGatewayException;
use App\Services\Documents\PracticeDocuments;
use App\Services\Gemini\GeminiPracticeFactsExtractor;
use App\Services\Grants\Reading\PdfText;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Compila la pratica dai documenti che lo studio ha già: domanda e concessione.
 *
 * Due momenti separati. La lettura conserva delle proposte, con la frase e la
 * pagina; sulla pratica arriva solo quello che una persona sceglie, un dato
 * per volta. Un valore già scritto non si cambia da solo.
 */
class PracticeFactsService
{
    public const APPLICATION = 'domanda_presentata';

    public const GRANT = 'provvedimento_concessione';

    /** @var array<string, array{label: string, kind: string, hint: string, from: list<string>}> */
    private const FIELDS = [
        'protocol_number' => ['label' => 'Protocollo della domanda', 'kind' => 'text', 'from' => [self::APPLICATION, self::GRANT],
            'hint' => 'numero di protocollo o codice assegnato alla DOMANDA, non quello del provvedimento'],
        'submitted_at' => ['label' => 'Data di presentazione', 'kind' => 'date', 'from' => [self::APPLICATION, self::GRANT],
            'hint' => 'data in cui la domanda è stata inviata o protocollata'],
        'cup' => ['label' => 'CUP', 'kind' => 'cup', 'from' => [self::APPLICATION, self::GRANT],
            'hint' => 'Codice Unico di Progetto dell\'impresa beneficiaria, 15 caratteri'],
        'planned_investment_amount' => ['label' => 'Investimento previsto', 'kind' => 'money', 'from' => [self::APPLICATION],
            'hint' => 'totale dell\'investimento proposto, senza IVA se è indicato'],
        'requested_aid_amount' => ['label' => 'Agevolazione richiesta', 'kind' => 'money', 'from' => [self::APPLICATION],
            'hint' => 'totale dell\'agevolazione richiesta'],
        'granted_at' => ['label' => 'Data di concessione', 'kind' => 'date', 'from' => [self::GRANT],
            'hint' => 'data del provvedimento di concessione'],
        'admitted_investment_amount' => ['label' => 'Investimento ammesso', 'kind' => 'money', 'from' => [self::GRANT],
            'hint' => 'totale dell\'investimento ammesso'],
        'granted_aid_amount' => ['label' => 'Agevolazione concessa', 'kind' => 'money', 'from' => [self::GRANT],
            'hint' => 'totale dell\'agevolazione concessa'],
        'investment_start_date' => ['label' => 'Inizio investimento', 'kind' => 'date', 'from' => [self::APPLICATION, self::GRANT],
            'hint' => 'data di inizio dell\'investimento, se è scritta come data'],
        'investment_end_date' => ['label' => 'Fine investimento', 'kind' => 'date', 'from' => [self::APPLICATION, self::GRANT],
            'hint' => 'data entro cui finire l\'investimento, se è scritta come data'],
        'interim_report_due_date' => ['label' => 'Scadenza del SAL', 'kind' => 'date', 'from' => [self::GRANT],
            'hint' => 'scadenza per presentare il primo stato di avanzamento, se è scritta come data'],
        'final_reporting_due_date' => ['label' => 'Scadenza della rendicontazione finale', 'kind' => 'date', 'from' => [self::GRANT],
            'hint' => 'scadenza per presentare la rendicontazione finale, se è scritta come data'],
    ];

    public function __construct(
        private readonly PracticeDocuments $documents,
        private readonly GeminiPracticeFactsExtractor $extractor,
        private readonly GrantApplicationService $applications,
        private readonly PdfText $pdf,
    ) {}

    /**
     * I documenti che si possono leggere, e le proposte che aspettano una scelta.
     *
     * @return array{documents: list<array<string, mixed>>, fields: list<array<string, mixed>>}
     */
    public function overview(GrantApplication $application): array
    {
        $read = $application->import_facts ?? [];
        $candidates = $this->documents->candidates($application, [self::APPLICATION, self::GRANT]);
        $current = $this->current($application);

        return [
            'documents' => $candidates->map(fn (array $row): array => [
                'id' => $row['document']->id,
                'title' => $row['document']->title,
                'file' => $row['document']->original_filename,
                'type' => $row['document']->documentType?->name,
                'tied' => $row['tied'],
                'read_at' => $read[$row['document']->id]['read_at'] ?? null,
            ])->values()->all(),
            'fields' => collect(self::FIELDS)->map(function (array $field, string $key) use ($candidates, $read, $current): array {
                $options = $candidates->pluck('document')
                    ->filter(fn (ClientDocument $document): bool => isset($read[$document->id]['facts'][$key]))
                    ->map(function (ClientDocument $document) use ($field, $key, $read, $current): array {
                        $fact = $read[$document->id]['facts'][$key];

                        return [
                            'document_id' => $document->id,
                            'document' => $document->title,
                            'text' => $this->text($field['kind'], $fact['value']),
                            'page' => $fact['page'],
                            'quote' => $fact['quote'],
                            'found' => $fact['found'],
                            'same' => $this->text($field['kind'], $current[$key]) === $this->text($field['kind'], $fact['value']),
                        ];
                    })->values()->all();

                return [
                    'key' => $key,
                    'label' => $field['label'],
                    'current' => $current[$key] === null ? null : $this->text($field['kind'], $current[$key]),
                    'options' => $options,
                ];
            })->filter(fn (array $field): bool => $field['options'] !== [])->values()->all(),
        ];
    }

    /**
     * Legge un documento e ne conserva le proposte. La pratica non cambia.
     *
     * @return int quanti dati ha trovato
     *
     * @throws RuntimeException con un motivo leggibile
     */
    public function read(GrantApplication $application, int $documentId): int
    {
        $row = $this->documents->candidates($application, [self::APPLICATION, self::GRANT])
            ->first(fn (array $row): bool => $row['document']->id === $documentId);
        $client = $application->client;

        if ($row === null || $client === null) {
            throw new RuntimeException('Il documento non è di questa pratica, o non è né una domanda né una concessione.');
        }

        $document = $row['document'];
        $extension = mb_strtolower(pathinfo((string) $document->original_filename, PATHINFO_EXTENSION));

        if (! in_array($extension, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
            throw new RuntimeException("«{$document->title}» non è un PDF né un'immagine: scrivi i dati a mano.");
        }

        $content = Storage::disk((string) $document->disk)->get((string) $document->path);

        if (! is_string($content) || $content === '') {
            throw new RuntimeException("Il file di «{$document->title}» non si legge dall'archivio.");
        }

        $code = (string) $document->documentType?->code;

        try {
            $facts = $this->extractor->extract(
                ['content' => $content, 'mime_type' => $document->mime_type ?? 'application/pdf'],
                $client,
                array_filter(self::FIELDS, fn (array $field): bool => in_array($code, $field['from'], true)),
            );
        } catch (AiGatewayException $exception) {
            throw new RuntimeException('La lettura non è partita: '.$exception->getMessage(), previous: $exception);
        }

        if ($facts === null) {
            throw new RuntimeException("Da «{$document->title}» non è arrivata una risposta leggibile: riprova, o scrivi i dati a mano.");
        }

        $text = $extension === 'pdf' ? (string) $this->pdf->plain($content) : '';
        $hasText = mb_strlen(trim($text)) >= 200;

        foreach ($facts as $key => $fact) {
            // Null: è una scansione, e il testo per controllare non c'è.
            $facts[$key]['found'] = $hasText ? $this->pdf->find($fact['quote'], 1, [1 => $text]) !== null : null;
        }

        DB::transaction(function () use ($application, $document, $facts): void {
            $locked = GrantApplication::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            $saved = $locked->import_facts ?? [];
            $saved[$document->id] = ['read_at' => Carbon::now()->toDateTimeString(), 'facts' => $facts];
            $locked->forceFill(['import_facts' => $saved])->saveQuietly();
        });
        $application->refresh();

        return count($facts);
    }

    /**
     * Scrive sulla pratica i dati scelti, dal documento scelto per ognuno.
     *
     * Il valore si prende da quello conservato, non da ciò che manda la pagina.
     *
     * @param  array<string, int>  $choices  campo => documento
     * @return int quanti dati ha scritto
     *
     * @throws ValidationException se messi insieme non tornano
     */
    public function apply(GrantApplication $application, array $choices, User $actor): int
    {
        $candidates = $this->documents->candidates($application, [self::APPLICATION, self::GRANT])
            ->pluck('document')->keyBy('id');
        $read = $application->import_facts ?? [];
        $data = [];

        foreach ($choices as $key => $documentId) {
            $fact = isset(self::FIELDS[$key]) && $candidates->has($documentId) ? ($read[$documentId]['facts'][$key] ?? null) : null;

            if ($fact === null) {
                throw ValidationException::withMessages(['choices' => 'Le proposte sono cambiate mentre sceglievi: ricarica la pagina e riprova.']);
            }

            $data[$key] = $fact['value'];
        }

        if ($data === []) {
            throw ValidationException::withMessages(['choices' => 'Scegli almeno un dato da riportare.']);
        }

        // «Richiesta il» la mette Growth: se la domanda è di prima, si sposta lei.
        if (isset($data['submitted_at']) && $application->requested_at !== null && $data['submitted_at'] < $application->requested_at->toDateString()) {
            $data['requested_at'] = $data['submitted_at'];
        }

        $problems = PracticeCoherence::problems([...$this->current($application), ...$data]);

        if ($problems !== []) {
            throw ValidationException::withMessages(['choices' => implode(' ', $problems)]);
        }

        DB::transaction(function () use ($application, $data, $choices, $candidates, $actor): void {
            $this->applications->update($application, $data, $actor);

            // Il provvedimento da cui vengono i dati resta attaccato alla pratica.
            $grant = collect($choices)->map(fn (int $id): ?ClientDocument => $candidates->get($id))
                ->first(fn (?ClientDocument $document): bool => $document?->documentType?->code === self::GRANT);

            if ($grant !== null && $application->grant_document_id === null) {
                $application->update(['grant_document_id' => $grant->id]);
            }
        });

        return count($choices);
    }

    /** @return array<string, string|float|null> */
    private function current(GrantApplication $application): array
    {
        return collect(self::FIELDS)->map(fn (array $field, string $key): string|float|null => $this->plain($application->{$key}))
            ->merge(['requested_at' => $this->plain($application->requested_at), 'disbursed_aid_amount' => $application->disbursed_aid_amount])
            ->all();
    }

    private function plain(mixed $value): string|float|null
    {
        return match (true) {
            $value instanceof Carbon => $value->toDateString(),
            is_float($value) => $value,
            blank($value) => null,
            default => (string) $value,
        };
    }

    private function text(string $kind, string|float|null $value): string
    {
        return match (true) {
            $value === null => '',
            $kind === 'money' => number_format((float) $value, 2, ',', '.').' €',
            $kind === 'date' => Carbon::parse((string) $value)->format('d/m/Y'),
            default => (string) $value,
        };
    }
}
