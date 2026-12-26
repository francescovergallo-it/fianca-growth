<?php

namespace App\Services\Clients;

use App\Models\Client;
use App\Services\Ai\Exceptions\AiGatewayException;
use App\Services\Gemini\GeminiVisuraExtractor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * Legge una visura caricata e restituisce una PROPOSTA: non salva niente.
 *
 * Un valore che non ha la forma giusta (una partita IVA di dieci cifre) non
 * si propone: si dice che va scritto a mano. Un campo vuoto si nota, uno
 * sbagliato no.
 */
class VisuraReader
{
    public function __construct(
        private readonly GeminiVisuraExtractor $extractor,
        private readonly VisuraStructure $structure,
    ) {}

    /**
     * @return array{fields: array<string, string>, missing: array<int, string>, structure?: array<string, mixed>}
     *
     * @throws AiGatewayException|RuntimeException
     */
    public function read(UploadedFile $file, Client $client, bool $byTheClient = false): array
    {
        $census = $this->extractor->extractOrFail([
            'mime_type' => (string) $file->getMimeType(),
            'content' => (string) $file->get(),
        ], $client, $byTheClient);

        $values = CompanyProfileFields::normalize(Arr::only($census, CompanyProfileFields::FROM_VISURA));

        $errors = Validator::make(
            $values,
            Arr::only(CompanyProfileFields::rules(), CompanyProfileFields::FROM_VISURA)
        )->errors();

        $fields = [];
        $missing = [];

        foreach (CompanyProfileFields::FROM_VISURA as $field) {
            $value = $values[$field] ?? null;

            if ($value === null || $errors->has($field)) {
                $missing[] = CompanyProfileFields::LABELS[$field];

                continue;
            }

            $fields[$field] = $value;
        }

        if ($fields === []) {
            throw new RuntimeException(
                'In questo file non ci sono i dati di una visura. Controlla che sia quello giusto, o compila a mano.'
            );
        }

        // Soci, amministratori e gli altri codici restano dello studio.
        return ['fields' => $fields, 'missing' => $missing] + ($byTheClient ? [] : ['structure' => $this->structure->propose($census, $client)]);
    }
}
