<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\Delegation;
use App\Models\GrantApplication;
use App\Models\SignatureAsset;
use App\Models\SignatureUsage;
use App\Models\User;
use App\Rules\FourDigitYear;
use App\Services\Signatures\SignatureVault;
use App\Services\Signatures\SignedModuleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Deleghe, timbri e firme di un'azienda, lato studio.
 *
 * Tre parti:
 *
 * - il **registro delle deleghe** (fase 9), che finalmente ha una pagina:
 *   chi autorizza chi, a fare cosa, con quale atto firmato, fino a quando;
 * - l'**archivio** di timbro e firma grafica, cifrati: chi ha il permesso
 *   dedicato vede un'anteprima (registrata), gli altri vedono solo che c'è;
 * - l'**applicazione** a un modulo generato dalla piattaforma, con tutte le
 *   condizioni del parere (vedi SignedModuleService) e il registro degli usi.
 *
 * Tutta la pagina risponde 404 a interruttore spento: una pagina «Deleghe e
 * firme» visibile ma inerte farebbe caricare timbri aspettandosi che servano.
 */
class ClientSignatureController extends Controller
{
    public function __construct(
        private readonly SignatureVault $vault,
        private readonly SignedModuleService $modules,
    ) {}

    public function index(Request $request, Client $client): Response
    {
        $this->attivo();
        Gate::authorize('view', $client);

        $utente = $request->user();
        $puoUsare = Gate::allows('signature.use');

        $deleghe = Delegation::query()
            ->where('client_id', $client->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (Delegation $d): array => [
                'id' => $d->id,
                'grantor_name' => $d->grantor_name,
                'grantor_role' => $d->grantor_role,
                'agent_name' => $d->agent_name,
                'agent_user_id' => $d->agent_user_id,
                'scope' => $d->scope,
                'limits' => $d->limits,
                'covers_signature_use' => $d->covers_signature_use,
                'valid_from' => $d->valid_from?->toDateString(),
                'valid_to' => $d->valid_to?->toDateString(),
                'in_force' => $d->isInForce(),
                'problem' => $d->problem(),
                'has_document' => $d->signed_document_id !== null,
            ])
            ->values()
            ->all();

        $archivio = SignatureAsset::query()
            ->where('client_id', $client->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (SignatureAsset $a): array => [
                'id' => $a->id,
                'kind' => $a->kind,
                'kind_label' => $a->kindLabel(),
                'uploaded_via' => $a->uploaded_via,
                'uploaded_at' => $a->created_at?->toDateTimeString(),
                'is_active' => $a->isActive(),
                'revoke_reason' => $a->revoke_reason,
            ])
            ->values()
            ->all();

        $usi = SignatureUsage::query()
            ->whereHas('asset', fn ($q) => $q->where('client_id', $client->id))
            ->with(['asset', 'user:id,name'])
            ->latest('used_at')
            ->limit(100)
            ->get()
            ->map(fn (SignatureUsage $u): array => [
                'id' => $u->id,
                'kind' => $u->asset?->kindLabel(),
                'module' => SignedModuleService::MODULES[$u->module] ?? $u->module,
                'used_by' => $u->user?->name,
                'used_at' => $u->used_at->toDateTimeString(),
                'delegation_id' => $u->delegation_id,
                'output_document_id' => $u->output_document_id,
            ])
            ->values()
            ->all();

        $pratiche = GrantApplication::query()
            ->where('client_id', $client->id)
            ->orderByDesc('id')
            ->get(['id', 'code'])
            ->map(fn (GrantApplication $p): array => [
                'id' => $p->id,
                'code' => $p->code ?? '#'.$p->id,
                'delegations' => $puoUsare ? $this->modules->usableDelegations($p, $utente) : [],
            ])
            ->values()
            ->all();

        $archivioDocumenti = ClientDocument::query()
            ->where('client_id', $client->id)
            ->where('source', '!=', ClientDocument::SOURCE_SIGNED_MODULE)
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'title'])
            ->map(fn (ClientDocument $d): array => ['id' => $d->id, 'title' => $d->title])
            ->values()
            ->all();

        return Inertia::render('Clients/Signatures', [
            'client' => ['id' => $client->id, 'company_name' => $client->company_name],
            'delegations' => $deleghe,
            'assets' => $archivio,
            'usages' => $usi,
            'applications' => $pratiche,
            'documents' => $archivioDocumenti,
            'staff' => User::query()
                ->get(['id', 'name', 'role'])
                ->filter(fn (User $u): bool => $u->isStaff())
                ->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])
                ->values()
                ->all(),
            'modules' => SignedModuleService::MODULES,
            'kinds' => SignatureAsset::KINDS,
            'can' => [
                'update' => Gate::allows('update', $client),
                'use_signatures' => $puoUsare,
            ],
        ]);
    }

    // ------------------------------------------------------------------
    // Il registro delle deleghe
    // ------------------------------------------------------------------

    public function storeDelegation(Request $request, Client $client): RedirectResponse
    {
        $this->attivo();
        Gate::authorize('update', $client);

        $dati = $request->validate([
            'grantor_name' => ['required', 'string', 'max:255'],
            'grantor_role' => ['nullable', 'string', 'max:255'],
            'agent_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'agent_name' => ['required_without:agent_user_id', 'nullable', 'string', 'max:255'],
            'scope' => ['required', 'string', 'max:5000'],
            'limits' => ['nullable', 'string', 'max:5000'],
            'covers_signature_use' => ['boolean'],
            'valid_from' => ['nullable', 'date', new FourDigitYear],
            'valid_to' => ['nullable', 'date', new FourDigitYear, 'after_or_equal:valid_from'],
            'signed_document_id' => [
                'nullable', 'integer',
                Rule::exists('client_documents', 'id')->where('client_id', $client->id),
            ],
            'grant_application_id' => [
                'nullable', 'integer',
                Rule::exists('grant_applications', 'id')->where('client_id', $client->id),
            ],
        ], [
            'scope.required' => 'Scrivi l\'oggetto della delega: che cosa autorizza.',
            'signed_document_id.exists' => 'L\'atto firmato deve essere un documento di questa azienda.',
        ]);

        $agente = filled($dati['agent_user_id'] ?? null) ? User::query()->find($dati['agent_user_id']) : null;

        Delegation::query()->create($dati + [
            'tenant_id' => $client->tenant_id ?? 'default',
            'client_id' => $client->id,
            'agent_name' => $agente->name ?? $dati['agent_name'],
            'covers_signature_use' => (bool) ($dati['covers_signature_use'] ?? false),
            'created_by' => $request->user()->id,
        ]);

        return back()->with('success', filled($dati['signed_document_id'] ?? null)
            ? 'Delega registrata.'
            : 'Delega registrata SENZA l\'atto firmato: finché non lo colleghi è un appunto, e non si usa.');
    }

    public function revokeDelegation(Request $request, Client $client, Delegation $delegation): RedirectResponse
    {
        $this->attivo();
        Gate::authorize('update', $client);
        abort_unless((int) $delegation->client_id === (int) $client->id, 404);

        $dati = $request->validate(['note' => ['required', 'string', 'max:1000']], [
            'note.required' => 'Scrivi perché si revoca: fra un anno «revocata» senza motivo non si ricostruisce.',
        ]);

        $delegation->update(['revoked_at' => Carbon::today(), 'revocation_note' => $dati['note']]);

        return back()->with('success', 'Delega revocata da oggi.');
    }

    // ------------------------------------------------------------------
    // L'archivio di timbro e firma
    // ------------------------------------------------------------------

    public function storeAsset(Request $request, Client $client): RedirectResponse
    {
        $this->attivo();
        Gate::authorize('update', $client);
        Gate::authorize('signature.use');

        $dati = $request->validate([
            'kind' => ['required', Rule::in(array_keys(SignatureAsset::KINDS))],
            'file' => ['required', 'file', 'max:2048'],
        ]);

        try {
            $this->vault->store($client, $dati['kind'], $request->file('file'), $request->user(), SignatureAsset::VIA_STUDIO);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Caricato e cifrato. Il precedente dello stesso tipo, se c\'era, è revocato.');
    }

    /**
     * L'anteprima, per chi ha il permesso dedicato.
     *
     * Non è un indirizzo pubblico: è una rotta autenticata che decifra in
     * memoria, registra la lettura e chiede al browser di non conservarla.
     */
    public function preview(Request $request, Client $client, SignatureAsset $signatureAsset): HttpResponse
    {
        $this->attivo();
        Gate::authorize('view', $client);
        Gate::authorize('signature.use');
        abort_unless((int) $signatureAsset->client_id === (int) $client->id, 404);

        try {
            $uri = $this->vault->dataUri($signatureAsset, $request->user(), 'anteprima');
        } catch (RuntimeException $e) {
            abort(404, $e->getMessage());
        }

        [, $base64] = explode(',', $uri, 2);

        return response((string) base64_decode($base64, true), 200, [
            'Content-Type' => $signatureAsset->mime_type,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);
    }

    public function revokeAsset(Request $request, Client $client, SignatureAsset $signatureAsset): RedirectResponse
    {
        $this->attivo();
        Gate::authorize('update', $client);
        abort_unless((int) $signatureAsset->client_id === (int) $client->id, 404);

        $dati = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);

        $this->vault->revoke($signatureAsset, $request->user(), (string) ($dati['reason'] ?? ''));

        return back()->with('success', 'Revocato: non si potrà più applicare.');
    }

    // ------------------------------------------------------------------
    // L'applicazione a un modulo
    // ------------------------------------------------------------------

    public function apply(Request $request, Client $client): RedirectResponse
    {
        $this->attivo();
        Gate::authorize('update', $client);

        $dati = $request->validate([
            'grant_application_id' => ['required', 'integer', Rule::exists('grant_applications', 'id')->where('client_id', $client->id)],
            'module' => ['required', Rule::in(array_keys(SignedModuleService::MODULES))],
            'delegation_id' => ['required', 'integer', Rule::exists('delegations', 'id')->where('client_id', $client->id)],
            'kinds' => ['required', 'array', 'min:1'],
            'kinds.*' => [Rule::in(array_keys(SignatureAsset::KINDS))],
            'confirm' => ['accepted'],
        ], [
            'confirm.accepted' => 'Serve la conferma esplicita: timbro e firma non si applicano senza.',
        ]);

        try {
            $documento = $this->modules->apply(
                GrantApplication::query()->findOrFail($dati['grant_application_id']),
                $dati['module'],
                Delegation::query()->findOrFail($dati['delegation_id']),
                $dati['kinds'],
                $request->user(),
                true,
            );
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', sprintf('Modulo generato con timbro e firma: «%s». L\'uso è registrato.', $documento->title));
    }

    private function attivo(): void
    {
        abort_unless($this->vault->enabled(), 404);
    }
}
