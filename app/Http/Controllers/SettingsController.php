<?php

namespace App\Http\Controllers;

use App\Mail\SettingsTestMail;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\Documents\LetterheadService;
use App\Services\Grants\Validation\GrantValidationService;
use App\Services\Settings\SettingsApplier;
use App\Services\Settings\SettingsManager;
use App\Support\Settings\SettingDefinition;
use App\Support\Settings\SettingsRegistry;
use App\Support\TlsVerification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Area Configurazioni, riservata all'admin.
 *
 * Raccoglie SMTP, chiavi API di Claude e Gemini e le regole di accesso degli
 * utenti. I segreti non escono mai in chiaro verso il frontend: la pagina
 * mostra una maschera e da dove arriva il valore in vigore.
 */
class SettingsController extends Controller
{
    public function index(Request $request, SettingsManager $settings, LetterheadService $letterhead): Response
    {
        $this->authorize('manageSettings', User::class);

        return Inertia::render('Settings/Index', [
            'groups' => SettingsRegistry::groups(),
            'settings' => $this->settingRows($settings),
            'lastUpdate' => $this->lastUpdate(),
            'logo' => [
                'image' => $letterhead->logoDataUri(),
                'own' => $letterhead->hasOwnLogo((string) $request->user()?->tenant_id),
            ],

            /*
             * Le voci di piattaforma le vede e le cambia solo il superadmin.
             *
             * Nascoste e non in sola lettura: una chiave API con un campo
             * grigio accanto invita a chiedere perche' non si possa toccare,
             * e la risposta - «quella la paghiamo noi» - non e' una
             * conversazione che l'interfaccia deve aprire.
             */
            'canEditPlatform' => (bool) $request->user()?->isSuperadmin(),
            'studio' => [
                'id' => $request->user()?->tenant_id,
                'name' => $request->user()?->tenant->name ?? $request->user()?->tenant_id,
            ],
            'environment' => [
                'name' => app()->environment(),
                'is_production' => app()->environment('production'),
                'debug' => (bool) config('app.debug'),
            ],
        ]);
    }

    public function update(
        Request $request,
        SettingsManager $settings,
        SettingsApplier $applier,
        GrantValidationService $validation
    ) {
        $this->authorize('manageSettings', User::class);

        $definitions = SettingsRegistry::keyed();
        $rules = [];

        foreach ($definitions as $key => $definition) {
            // Le chiavi contengono punti: in validazione vanno protetti,
            // altrimenti Laravel le interpreta come campi annidati.
            $rules[str_replace('.', '\.', $key)] = $definition->rules;
        }

        $request->validate($rules, [], $this->validationAttributes($definitions));

        $this->abortOnPlatformKeys($request, $definitions);

        // I nomi dei campi contengono punti: vanno letti dall'array piatto,
        // perché $request->input('mail.host') cercherebbe un campo annidato
        // ['mail' => ['host' => ...]] e troverebbe sempre null.
        $input = $request->all();
        $payload = [];

        foreach ($definitions as $key => $definition) {
            // Assente perché non gli compete, non perché l'abbia spenta.
            if (! $definition->isTenantScoped() && ! ($request->user()?->isSuperadmin() ?? false)) {
                continue;
            }

            if ($definition->isBoolean()) {
                // Una checkbox non spuntata non viene spedita dal browser:
                // l'assenza del campo significa "disattivata".
                $payload[$key] = filter_var($input[$key] ?? false, FILTER_VALIDATE_BOOL);

                continue;
            }

            if (! array_key_exists($key, $input)) {
                continue;
            }

            $payload[$key] = $input[$key];
        }

        $required = GrantValidationService::SETTING;
        $tenant = (string) $request->user()?->tenant_id;

        if (($payload[$required] ?? false) && ! $validation->isRequired($tenant) && ! $validation->hasValidators($tenant)) {
            throw ValidationException::withMessages([
                $required => 'Nessuno ha ancora il permesso «Valida bandi»: le nuove pratiche resterebbero ferme. Dallo prima a una persona, dalla pagina Utenti.',
            ]);
        }

        $changed = $settings->setMany($payload, $request->user());
        $applier->apply();

        if ($changed === []) {
            return back()->with('success', 'Nessuna modifica da salvare.');
        }

        return back()->with('success', 'Configurazione aggiornata ('.count($changed).' voci).');
    }

    /**
     * Riporta una singola impostazione al valore del file .env.
     */
    public function reset(Request $request, SettingsManager $settings, SettingsApplier $applier)
    {
        $this->authorize('manageSettings', User::class);

        $validated = $request->validate([
            'key' => ['required', 'string'],
        ]);

        $definition = SettingsRegistry::find($validated['key']);

        if ($definition === null) {
            return back()->with('error', 'Impostazione non riconosciuta.');
        }

        // Stesso limite del salvataggio: «ripristina» su una voce di
        // piattaforma la cambierebbe per tutti gli studi.
        if (! $definition->isTenantScoped() && ! ($request->user()?->isSuperadmin() ?? false)) {
            abort(403);
        }

        $settings->forget($validated['key']);
        $applier->apply();

        return back()->with('success', 'Impostazione riportata al valore di ambiente.');
    }

    /**
     * Invio di prova all'indirizzo dell'admin che lo richiede.
     */
    public function testMail(Request $request, SettingsApplier $applier)
    {
        $this->authorize('manageSettings', User::class);

        $applier->apply();

        $recipient = (string) $request->user()->email;

        try {
            Mail::to($recipient)->send(new SettingsTestMail(
                requestedBy: (string) $request->user()->name,
            ));
        } catch (Throwable $exception) {
            Log::warning('[Impostazioni] Prova di invio email fallita.', [
                'message' => $exception->getMessage(),
            ]);

            return back()->with('error', 'Invio non riuscito: '.$exception->getMessage());
        }

        if (config('mail.default') === 'log') {
            return back()->with('success',
                'Modalità "solo log" attiva: il messaggio è stato scritto nel file di log, non spedito.'
            );
        }

        return back()->with('success', 'Email di prova inviata a '.$recipient.'.');
    }

    /**
     * Verifica che la chiave API risponda, senza generare contenuti.
     * Usa gli endpoint di elenco modelli: sono chiamate leggere.
     */
    public function testAi(Request $request, SettingsManager $settings, SettingsApplier $applier)
    {
        $this->authorize('manageSettings', User::class);

        $applier->apply();

        $validated = $request->validate([
            'provider' => ['required', 'in:claude,gemini'],
        ]);

        $provider = $validated['provider'];
        $apiKey = (string) ($settings->get("ai.{$provider}.api_key") ?? '');

        if ($apiKey === '') {
            return back()->with('error', 'Nessuna chiave API configurata per '.$this->providerLabel($provider).'.');
        }

        try {
            $response = $provider === 'claude'
                ? $this->pingClaude($apiKey)
                : $this->pingGemini($apiKey);
        } catch (Throwable $exception) {
            Log::warning('[Impostazioni] Verifica chiave AI fallita.', [
                'provider' => $provider,
                'message' => $exception->getMessage(),
            ]);

            return back()->with('error',
                'Connessione a '.$this->providerLabel($provider).' non riuscita: '.$exception->getMessage()
            );
        }

        if ($response['ok']) {
            return back()->with('success',
                $this->providerLabel($provider).': chiave valida'
                .($response['detail'] === '' ? '.' : ' ('.$response['detail'].').')
            );
        }

        return back()->with('error',
            $this->providerLabel($provider).': chiave rifiutata'
            .($response['detail'] === '' ? '.' : ' — '.$response['detail'].'.')
        );
    }

    /**
     * @return array{ok: bool, detail: string}
     */
    private function pingClaude(string $apiKey): array
    {
        $response = Http::timeout(15)
            ->withOptions(['verify' => TlsVerification::for('claude')])
            ->withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
            ])
            ->get('https://api.anthropic.com/v1/models');

        if (! $response->successful()) {
            return [
                'ok' => false,
                'detail' => 'HTTP '.$response->status(),
            ];
        }

        $models = (array) ($response->json('data') ?? []);

        return [
            'ok' => true,
            'detail' => count($models).' modelli disponibili',
        ];
    }

    /**
     * @return array{ok: bool, detail: string}
     */
    private function pingGemini(string $apiKey): array
    {
        $response = Http::timeout(15)
            ->withOptions(['verify' => TlsVerification::for('gemini')])
            ->get('https://generativelanguage.googleapis.com/v1beta/models', [
                'key' => $apiKey,
            ]);

        if (! $response->successful()) {
            return [
                'ok' => false,
                'detail' => 'HTTP '.$response->status(),
            ];
        }

        $models = (array) ($response->json('models') ?? []);

        return [
            'ok' => true,
            'detail' => count($models).' modelli disponibili',
        ];
    }

    private function providerLabel(string $provider): string
    {
        return $provider === 'claude' ? 'Claude (Anthropic)' : 'Gemini (Google)';
    }

    /**
     * Righe per il frontend. Per i segreti non c'è il valore, solo la
     * maschera e l'informazione che una chiave è configurata.
     *
     * @return array<int, array<string, mixed>>
     */
    private function settingRows(SettingsManager $settings): array
    {
        return array_map(function (SettingDefinition $definition) use ($settings): array {
            $row = $definition->toArray();
            $row['source'] = $settings->source($definition->key);
            $row['tenant_scoped'] = $definition->isTenantScoped();
            $row['configured'] = $settings->isConfigured($definition->key);
            $row['overridden'] = $settings->hasOwnRow($definition->key);

            if ($definition->secret) {
                $row['value'] = null;
                $row['masked'] = $settings->maskedValue($definition->key);

                return $row;
            }

            $value = $settings->get($definition->key);
            $row['value'] = $definition->isBoolean() ? (bool) $value : $value;
            $row['masked'] = null;

            return $row;
        }, SettingsRegistry::definitions());
    }

    /**
     * Rifiuta le voci di piattaforma a chi non e' superadmin.
     *
     * Il controllo sta qui e non solo nell'interfaccia: i campi di piattaforma
     * non vengono disegnati per un amministratore di studio, ma una richiesta
     * scritta a mano li conterrebbe comunque, e scartarli in silenzio darebbe
     * un «salvato» che non ha salvato quella voce.
     *
     * @param  array<string, SettingDefinition>  $definitions
     */
    private function abortOnPlatformKeys(Request $request, array $definitions): void
    {
        if ($request->user()?->isSuperadmin() ?? false) {
            return;
        }

        foreach (array_keys($request->all()) as $key) {
            $definition = $definitions[$key] ?? null;

            if ($definition !== null && ! $definition->isTenantScoped()) {
                abort(403, 'Questa impostazione vale per tutta la piattaforma.');
            }
        }
    }

    /**
     * @return array<string, string>|null
     */
    private function lastUpdate(): ?array
    {
        $last = AppSetting::query()
            ->with('updatedBy:id,name')
            ->when(
                ! (request()->user()?->isSuperadmin() ?? false),
                fn ($query) => $query->whereIn('tenant_id', [
                    AppSetting::PLATFORM,
                    request()->user()?->tenant_id,
                ])
            )
            ->latest('updated_at')
            ->first();

        if ($last === null) {
            return null;
        }

        return [
            'at' => optional($last->updated_at)->format('d/m/Y H:i'),
            'by' => $last->updatedBy === null ? 'sconosciuto' : $last->updatedBy->name,
        ];
    }

    /**
     * @param  array<string, SettingDefinition>  $definitions
     * @return array<string, string>
     */
    private function validationAttributes(array $definitions): array
    {
        $attributes = [];

        foreach ($definitions as $key => $definition) {
            $attributes[str_replace('.', '\.', $key)] = mb_strtolower($definition->label);
        }

        return $attributes;
    }
}
