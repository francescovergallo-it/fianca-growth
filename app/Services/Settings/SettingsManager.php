<?php

namespace App\Services\Settings;

use App\Enums\AuditAction;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Settings\SettingDefinition;
use App\Support\Settings\SettingsRegistry;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Lettura e scrittura delle impostazioni salvate a database.
 *
 * Precedenza: valore a database -> valore di configurazione (.env o default
 * del file config). Così l'applicazione funziona identica a tabella vuota e
 * il passaggio al pannello è progressivo.
 *
 * I valori segreti sono cifrati con la APP_KEY. Non esiste alcun metodo che
 * li restituisca al frontend: `maskedValue()` ne mostra solo le ultime cifre.
 */
class SettingsManager
{
    /**
     * Cache in memoria per la durata della richiesta.
     *
     * @var array<string, array{value: string|null, encrypted: bool}>|null
     */
    private ?array $loaded = null;

    public function __construct(private AuditLogger $audit) {}

    /**
     * Valore effettivo di un'impostazione, con riserva sulla configurazione.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $definition = SettingsRegistry::find($key);
        $raw = $this->rawValue($key);

        if ($raw === null) {
            return $definition?->configValue() ?? $default;
        }

        return $definition === null ? $raw : $this->castOut($definition, $raw);
    }

    /**
     * Valore salvato a database, decifrato se necessario.
     * Ritorna null quando l'impostazione non è stata personalizzata.
     */
    public function rawValue(string $key): ?string
    {
        $row = $this->all()[$key] ?? null;

        if ($row === null) {
            return null;
        }

        if (! $row['encrypted']) {
            return $row['value'];
        }

        if ($row['value'] === null || $row['value'] === '') {
            return null;
        }

        try {
            return Crypt::decryptString($row['value']);
        } catch (Throwable) {
            // Tipicamente: APP_KEY cambiata dopo il salvataggio.
            Log::warning('[Impostazioni] Valore cifrato non decifrabile.', ['key' => $key]);

            return null;
        }
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->all());
    }

    /**
     * True quando esiste un valore utilizzabile, a database o in configurazione.
     * Serve a dire all'interfaccia "la chiave è configurata" senza mostrarla.
     */
    public function isConfigured(string $key): bool
    {
        return filled($this->get($key));
    }

    /**
     * Maschera di un segreto: niente che permetta di ricostruirlo, solo
     * quanto basta a riconoscere quale chiave è salvata.
     */
    public function maskedValue(string $key): ?string
    {
        $value = (string) ($this->get($key) ?? '');

        if ($value === '') {
            return null;
        }

        $visible = mb_substr($value, -4);

        return str_repeat('•', 12).$visible;
    }

    /**
     * Da dove arriva il valore in vigore: utile all'admin per capire se una
     * chiave viene dal pannello o è ancora quella del file .env.
     */
    public function source(string $key): string
    {
        if ($this->rawValue($key) !== null) {
            return 'database';
        }

        return filled(SettingsRegistry::find($key)?->configValue()) ? 'env' : 'assente';
    }

    /**
     * Salva un gruppo di impostazioni. Un valore null o stringa vuota su un
     * campo segreto significa "non modificare": così il form può rimandare la
     * maschera senza cancellare la chiave.
     *
     * @param  array<string, mixed>  $values
     * @return array<int, string> chiavi effettivamente modificate
     */
    public function setMany(array $values, ?User $actor = null): array
    {
        $changed = [];

        DB::transaction(function () use ($values, $actor, &$changed): void {
            foreach ($values as $key => $value) {
                $definition = SettingsRegistry::find($key);

                if ($definition === null) {
                    continue;
                }

                if ($definition->secret && blank($value)) {
                    continue;
                }

                if ($this->persist($definition, $value, $actor)) {
                    $changed[] = $key;
                }
            }
        });

        if ($changed !== []) {
            $this->flush();

            // Si registra QUALI chiavi sono cambiate, mai il loro valore.
            $this->audit->log(
                action: AuditAction::SettingsUpdated,
                meta: ['keys' => $changed],
                actor: $actor,
            );
        }

        return $changed;
    }

    /**
     * Riporta un'impostazione al valore di configurazione (.env).
     */
    public function forget(string $key): void
    {
        AppSetting::query()->where('key', $key)->delete();
        $this->flush();
    }

    public function flush(): void
    {
        $this->loaded = null;
    }

    /**
     * Tutte le righe salvate, indicizzate per chiave.
     *
     * @return array<string, array{value: string|null, encrypted: bool}>
     */
    private function all(): array
    {
        if ($this->loaded !== null) {
            return $this->loaded;
        }

        // Durante le migration iniziali la tabella può non esistere ancora:
        // in quel caso si lavora solo con i valori di configurazione.
        if (! $this->tableExists()) {
            return $this->loaded = [];
        }

        $rows = [];

        foreach (AppSetting::query()->get(['key', 'value', 'is_encrypted']) as $setting) {
            $rows[$setting->key] = [
                'value' => $setting->getRawOriginal('value'),
                'encrypted' => (bool) $setting->is_encrypted,
            ];
        }

        return $this->loaded = $rows;
    }

    private function tableExists(): bool
    {
        try {
            return Schema::hasTable('app_settings');
        } catch (Throwable) {
            return false;
        }
    }

    private function persist(SettingDefinition $definition, mixed $value, ?User $actor): bool
    {
        $normalized = $this->castIn($definition, $value);
        $current = $this->rawValue($definition->key);

        // Un valore vuoto, o uguale a quello già in vigore nel .env, non
        // viene salvato: la tabella contiene solo le vere personalizzazioni
        // e "ripristina .env" resta lo stato naturale.
        if ($normalized === null || $normalized === $this->configAsString($definition)) {
            if ($current === null) {
                return false;
            }

            AppSetting::query()->where('key', $definition->key)->delete();

            return true;
        }

        if ($current === $normalized) {
            return false;
        }

        AppSetting::query()->updateOrCreate(
            ['key' => $definition->key],
            [
                'value' => $definition->secret ? Crypt::encryptString($normalized) : $normalized,
                'is_encrypted' => $definition->secret,
                'group' => $definition->group,
                'updated_by' => $actor?->id,
            ]
        );

        return true;
    }

    /**
     * Il valore di configurazione (.env o default) nella stessa forma in cui
     * verrebbe salvato, per poter confrontare i due.
     */
    private function configAsString(SettingDefinition $definition): ?string
    {
        $configValue = $definition->configValue();

        if ($definition->isBoolean()) {
            return $configValue ? '1' : '0';
        }

        return blank($configValue) ? null : $this->castIn($definition, $configValue);
    }

    /**
     * Normalizza il valore in arrivo dal form nella stringa da salvare.
     */
    private function castIn(SettingDefinition $definition, mixed $value): ?string
    {
        if ($definition->isBoolean()) {
            return filter_var($value, FILTER_VALIDATE_BOOL) ? '1' : '0';
        }

        if (blank($value)) {
            return null;
        }

        if ($definition->isNumber()) {
            return (string) (int) $value;
        }

        return trim((string) $value);
    }

    /**
     * Riconverte il valore salvato nel tipo atteso dall'applicazione.
     */
    private function castOut(SettingDefinition $definition, string $raw): mixed
    {
        if ($definition->isBoolean()) {
            return $raw === '1';
        }

        if ($definition->isNumber()) {
            return (int) $raw;
        }

        return $raw;
    }
}
