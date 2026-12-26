<?php

namespace App\Services\Grants\Fit;

use App\Enums\CompanySizeClass;
use App\Models\Client;

/**
 * Gli addetti in scheda sono troppi per la dimensione indicata?
 *
 * È un dubbio, non una risposta: gli addetti non sono le ULA, e contano anche
 * fatturato, totale di bilancio e imprese collegate. La dimensione la cambia
 * una persona.
 */
class SizeDoubt
{
    public function __construct(private readonly CompanyTraits $traits) {}

    /** @return array{text: string, note: string, url: string, action: string}|null */
    public function for(Client $client): ?array
    {
        $size = $this->traits->size($client);
        $limit = $size === null ? null : (self::limits()[$size->value] ?? null);

        // Solo in eccesso: pochi addetti non bastano a dire «più piccola».
        if ($limit === null || $client->employees_count === null || $client->employees_count < $limit || $this->confirmed($client)) {
            return null;
        }

        $computed = CompanySizeClass::tryFrom((string) $client->company_size_computed) !== null;
        $people = number_format($client->employees_count, 0, ',', '.').($client->employees_count === 1 ? ' addetto' : ' addetti');
        $on = $client->employees_counted_on === null ? '' : ' al '.$client->employees_counted_on->format('d/m/Y');

        $read = $client->employees_source === Client::HEADCOUNT_VISURA;

        return [
            'text' => sprintf(
                '%s %s%s, ma %s %s (meno di %d occupati). Verifica la dimensione.',
                $read ? 'La visura riporta' : 'In scheda risultano',
                $people, $on,
                $computed ? 'dai bilanci risulta' : ($read ? 'la scheda dice' : 'la dimensione indicata è'),
                $size->value, $limit
            ),
            'note' => 'Growth non la cambia da solo: gli addetti non sono le ULA, e contano anche fatturato, totale di bilancio e imprese collegate. '
                .($computed
                    ? 'Controlla i bilanci e le imprese collegate, poi conferma la dimensione nel profilo aziendale.'
                    : 'Se la dimensione è giusta, inserisci il bilancio con le ULA nel profilo aziendale e confermala lì.')
                .' Fino ad allora nei bandi resta «Da verificare».',
            'url' => $computed ? route('clients.profile.show', $client) : route('clients.edit', $client).'#company_size',
            'action' => $computed ? 'Controlla nel profilo aziendale' : 'Correggi la dimensione',
        ];
    }

    /** @return array<string, int> gli occupati da cui una classe non basta più */
    public static function limits(): array
    {
        return array_map(
            fn (array $limits): int => (int) $limits['max_employees_ula'],
            (array) config('finanza.company_size.thresholds', [])
        );
    }

    /** Chi ha confermato la dimensione dopo quella data gli addetti li ha già pesati. */
    private function confirmed(Client $client): bool
    {
        return $client->company_size_verified_by_operator
            && ($client->employees_counted_on === null || $client->company_size_verified_at?->gte($client->employees_counted_on));
    }
}
