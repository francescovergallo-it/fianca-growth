<?php

namespace App\Services\Documents;

use App\Models\DocumentType;
use App\Models\DocumentTypeValidity;
use App\Services\Settings\SettingsManager;
use App\Services\Tenancy\TenantContext;

/**
 * Quanto vale un documento per lo studio, e quando ricordarne la scadenza.
 */
class DocumentValidity
{
    /** @var array<string, array<int, int|null>> */
    private array $byTenant = [];

    public function __construct(
        private readonly TenantContext $tenants,
        private readonly SettingsManager $settings,
    ) {}

    /**
     * I giorni di validità del tipo per lo studio corrente. Null = non scade a giorni.
     */
    public function daysFor(DocumentType $type): ?int
    {
        $own = $this->ownValues();

        return array_key_exists((int) $type->id, $own) ? $own[(int) $type->id] : $type->default_validity_days;
    }

    /**
     * @param  array<int, int|null>  $days  per id del tipo
     */
    public function save(string $tenantId, array $days): void
    {
        $types = DocumentType::query()->whereKey(array_keys($days))->get()
            ->filter(fn (DocumentType $type): bool => $type->hasEditableValidity());

        foreach ($types as $type) {
            $row = DocumentTypeValidity::query()->withoutGlobalScopes()
                ->where(['tenant_id' => $tenantId, 'document_type_id' => $type->id]);

            // Uguale al valore comune: niente riga, così ne segue anche i cambi.
            if ($days[$type->id] === $type->default_validity_days) {
                $row->delete();

                continue;
            }

            $own = $row->first() ?? new DocumentTypeValidity(['tenant_id' => $tenantId, 'document_type_id' => $type->id]);
            $own->fill(['validity_days' => $days[$type->id]])->save();
        }

        unset($this->byTenant[$tenantId]);
    }

    /**
     * Quanti giorni prima della scadenza si avvisa, dal più lontano.
     *
     * @return list<int>
     */
    public function reminderDays(): array
    {
        preg_match_all('/\d+/', (string) $this->settings->get('studio.document_expiry_steps', '30, 7'), $found);
        $days = array_values(array_unique(array_filter(array_map('intval', $found[0]))));
        rsort($days);

        return $days;
    }

    /**
     * L'intervallo in cui cade un documento: il più vicino alla scadenza già raggiunto.
     */
    public function reminderFor(int $daysLeft): ?int
    {
        $reached = array_filter($this->reminderDays(), fn (int $step): bool => $daysLeft <= $step);

        return $reached === [] ? null : min($reached);
    }

    /**
     * @return array<int, int|null>
     */
    private function ownValues(): array
    {
        $tenantId = $this->tenants->tenantId();

        // Fuori da uno studio (code senza contesto) vale il valore comune.
        if ($tenantId === null) {
            return [];
        }

        return $this->byTenant[$tenantId] ??= DocumentTypeValidity::query()->withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->pluck('validity_days', 'document_type_id')
            ->map(fn ($days): ?int => $days === null ? null : (int) $days)
            ->all();
    }
}
