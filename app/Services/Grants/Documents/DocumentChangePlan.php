<?php

namespace App\Services\Grants\Documents;

use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantDocumentRequirement;

/**
 * Che cosa cambia sulle pratiche di un bando: si mostra prima, si applica dopo.
 */
final readonly class DocumentChangePlan
{
    /** @var array<int, array{id: int, code: string, client: string|null, changes: array<int, string>, skipped: array<int, string>}> */
    public array $applications;

    /** Riconosce l'anteprima: se cambia qualcosa, la vecchia conferma non vale. */
    public string $token;

    /**
     * @param  array<int, array{id: int, code: string, client: string|null, changes: array<int, string>, skipped: array<int, string>}>  $applications
     * @param  array<int, array{application: GrantApplication, action: string|null, row: GrantApplicationDocument|null, requirement: GrantDocumentRequirement|null, number: int}>  $steps
     */
    public function __construct(int $programId, array $applications, public array $steps)
    {
        $this->applications = $applications;
        $this->token = hash('sha256', (string) json_encode([$programId, $applications]));
    }

    /** Le pratiche che cambiano davvero. */
    public function involved(): int
    {
        return count(array_filter($this->applications, fn (array $a): bool => $a['changes'] !== []));
    }

    public function needsConfirmation(): bool
    {
        return $this->applications !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['token' => $this->token, 'applications' => $this->applications, 'involved' => $this->involved()];
    }
}
