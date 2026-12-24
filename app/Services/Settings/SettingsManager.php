<?php

namespace App\Services\Settings;

use App\Enums\AuditAction;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\TenantContext;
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
 * Precedenza, dal più specifico: **valore dello studio corrente** -> valore di
 * piattaforma -> valore di configurazione (.env o default del file config).
 * Così l'applicazione funziona identica a tabella vuota, il passaggio al
 * pannello è progressivo, e uno studio che non ha personalizzato niente usa i
 * valori della piattaforma.
 *
 * Dove finisce quello che si salva lo decide lo **scope** della definizione:
 * le voci di piattaforma (chiavi AI, regole di accesso) si scrivono su `'*'` e
 * solo un superadmin le tocca; quelle di studio si scrivono sul tenant di chi
 * salva. La distinzione non è cosmetica: senza, l'amministratore di uno studio
 * cambierebbe la configurazione di tutti gli altri.
 *
 * I valori segreti sono cifrati con la APP_KEY. Non esiste alcun metodo che
 * li restituisca al frontend: `maskedValue()` ne mostra solo le ultime cifre.
 */
class SettingsManager
{
    /**
     * Cache in memoria per la durata della richiesta, per studio.
     *
     * Indicizzata sul tenant: dentro un `runAs()` si leggono le impostazioni
     * di un altro studio, e una cache sola restituirebbe quelle del primo.
     *
     * @var array<string, array<string, array{value: string|null, encrypted: bool}>>
     */
    private array $loaded = [];

    public function __construct(
        private AuditLogger $audit,
        private TenantContext $tenants,
    ) {}

    /**
     * Lo studio di cui si stanno leggendo le impostazioni.
     *
     * Fuori da una richiesta (comandi, job) non c'è uno studio corrente e
     * valgono i valori di piattaforma: un job che deve usare quelli di uno
     * studio preciso si avvolge in `TenantRuntime::forTenant()`.
     */
    private function currentTenant(): string
    {
        return $this->tenants->tenantId() ?? AppSetting::PLATFORM;
    }

    /**
     * Dove si scrive il valore di questa impostazione.
     */
    public function targetTenantFor(SettingDefinition $definition): string
    {
        return $definition->isTenantScoped()
            ? $this->currentTenant()
            : AppSetting::PLATFORM;
    }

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
        return $this->decode($this->all()[$key] ?? null, $key);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->all());
    }

    /**
     * Esiste una riga nello scope che questo utente puo' azzerare?
     *
     * Non basta «esiste una riga»: per una voce di studio la riga potrebbe
     * stare sulla piattaforma, e il pulsante «ripristina» cancellerebbe
     * niente. Un comando che non fa niente e dice «fatto» e' peggio di un
     * pulsante assente.
     */
    public function hasOwnRow(string $key): bool
    {
        $definition = SettingsRegistry::find($key);

        if ($definition === null) {
            return false;
        }

        $tenant = $this->targetTenantFor($definition);

        return array_key_exists($key, $this->rowsFor($tenant));
    }

    /**
     * Il valore di riserva: quello di piattaforma, o la configurazione.
     *
     * Serve a due cose: non salvare una personalizzazione di studio identica
     * alla riserva, e dire all'interfaccia da dove arriva il valore in vigore.
     */
    public function platformRawValue(string $key): ?string
    {
        return $this->decode($this->rowsFor(AppSetting::PLATFORM)[$key] ?? null, $key);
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
        $tenant = $this->currentTenant();

        if ($tenant !== AppSetting::PLATFORM
            && $this->decode($this->rowsFor($tenant)[$key] ?? null, $key) !== null) {
            return 'studio';
        }

        if ($this->platformRawValue($key) !== null) {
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
                meta: ['keys' => $changed, ...$this->switchesIn($changed)],
                actor: $actor,
            );
        }

        return $changed;
    }

    /**
     * Riporta un'impostazione al valore di riserva.
     *
     * Per una voce di studio vuol dire tornare al valore di piattaforma; per
     * una di piattaforma, al `.env`. Si cancella solo la riga dello scope
     * corretto: cancellare quella di piattaforma mentre si voleva azzerare una
     * personalizzazione di studio cambierebbe la configurazione di tutti.
     */
    public function forget(string $key): void
    {
        $definition = SettingsRegistry::find($key);

        $tenant = $definition === null
            ? $this->currentTenant()
            : $this->targetTenantFor($definition);

        $deleted = AppSetting::query()
            ->where('tenant_id', $tenant)
            ->where('key', $key)
            ->delete();

        $this->flush();

        if ($deleted > 0) {
            $this->audit->log(
                action: AuditAction::SettingsUpdated,
                meta: ['keys' => [$key], 'ripristinate' => [$key]],
            );
        }
    }

    /**
     * Di un interruttore il registro dice anche se è stato acceso o spento.
     *
     * @param  array<int, string>  $changed
     * @return array<string, array<int, string>>
     */
    private function switchesIn(array $changed): array
    {
        $switches = array_filter($changed, fn (string $key): bool => SettingsRegistry::find($key)?->isBoolean() ?? false);

        return array_filter([
            'attivate' => array_values(array_filter($switches, fn (string $key): bool => $this->rawValue($key) === '1')),
            'disattivate' => array_values(array_filter($switches, fn (string $key): bool => $this->rawValue($key) !== '1')),
        ]);
    }

    public function flush(): void
    {
        $this->loaded = [];
    }

    /**
     * Le righe in vigore per lo studio corrente: le sue sopra quelle di
     * piattaforma.
     *
     * @return array<string, array{value: string|null, encrypted: bool}>
     */
    private function all(): array
    {
        $tenant = $this->currentTenant();

        if ($tenant === AppSetting::PLATFORM) {
            return $this->rowsFor(AppSetting::PLATFORM);
        }

        return [
            ...$this->rowsFor(AppSetting::PLATFORM),
            ...$this->rowsFor($tenant),
        ];
    }

    /**
     * Le righe di un singolo scope, indicizzate per chiave.
     *
     * @return array<string, array{value: string|null, encrypted: bool}>
     */
    private function rowsFor(string $tenant): array
    {
        if (array_key_exists($tenant, $this->loaded)) {
            return $this->loaded[$tenant];
        }

        // Durante le migration iniziali la tabella può non esistere ancora:
        // in quel caso si lavora solo con i valori di configurazione.
        if (! $this->tableExists()) {
            return $this->loaded[$tenant] = [];
        }

        $rows = [];

        $query = AppSetting::query();

        // La colonna arriva con una migrazione successiva alla tabella: senza
        // questo controllo, migrare da zero solleverebbe all'avvio.
        if (Schema::hasColumn('app_settings', 'tenant_id')) {
            $query->where('tenant_id', $tenant);
        } elseif ($tenant !== AppSetting::PLATFORM) {
            return $this->loaded[$tenant] = [];
        }

        foreach ($query->get(['key', 'value', 'is_encrypted']) as $setting) {
            $rows[$setting->key] = [
                'value' => $setting->getRawOriginal('value'),
                'encrypted' => (bool) $setting->is_encrypted,
            ];
        }

        return $this->loaded[$tenant] = $rows;
    }

    /**
     * Decifra una riga, se serve.
     *
     * @param  array{value: string|null, encrypted: bool}|null  $row
     */
    private function decode(?array $row, string $key): ?string
    {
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
            Log::warning('[Impostazioni] Valore cifrato non decifrabile.', ['key' => $key]);

            return null;
        }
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
        $tenant = $this->targetTenantFor($definition);
        $current = $this->decode($this->rowsFor($tenant)[$definition->key] ?? null, $definition->key);

        // Prima di ogni altra cosa: il valore salvato è già in `config()`, quindi
        // confrontato con la riserva sembrerebbe superfluo e verrebbe cancellato.
        if ($current === $normalized) {
            return false;
        }

        // Un valore vuoto, o uguale alla riserva già in vigore, non viene
        // salvato: la tabella contiene solo le vere personalizzazioni e
        // «ripristina» resta lo stato naturale.
        if ($normalized === null || $normalized === $this->fallbackAsString($definition, $tenant)) {
            if ($current === null) {
                return false;
            }

            AppSetting::query()
                ->where('tenant_id', $tenant)
                ->where('key', $definition->key)
                ->delete();

            return true;
        }

        AppSetting::query()->updateOrCreate(
            ['tenant_id' => $tenant, 'key' => $definition->key],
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
     * La riserva di questa impostazione, nella forma in cui verrebbe salvata.
     *
     * Per una voce di studio la riserva è il valore di **piattaforma** se
     * esiste, altrimenti la configurazione. Confrontare con la sola
     * configurazione avrebbe salvato come personalizzazione un valore identico
     * a quello di piattaforma, cioè una riga che non cambia niente.
     */
    private function fallbackAsString(SettingDefinition $definition, string $tenant): ?string
    {
        if ($tenant !== AppSetting::PLATFORM) {
            $piattaforma = $this->platformRawValue($definition->key);

            if ($piattaforma !== null) {
                return $piattaforma;
            }
        }

        return $this->configAsString($definition);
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
