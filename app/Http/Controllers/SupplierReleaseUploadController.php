<?php

namespace App\Http\Controllers;

use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\SupplierRelease;
use App\Models\User;
use App\Services\Documents\ClientDocumentService;
use App\Services\Grants\SupplierReleaseService;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * La pagina pubblica da cui il fornitore carica la liberatoria firmata.
 *
 * Senza accesso: il fornitore non ha un utente, e non deve averne uno per
 * rimandare un foglio. Quello che lo protegge è il token — 64 caratteri
 * casuali, monouso, con scadenza — e quello che la pagina mostra: il nome
 * dell'impresa e la descrizione dell'acquisto, niente importi, niente
 * fatture, niente altro della pratica. Chi trova il link in una casella altrui
 * vede a chi è rivolto, e basta.
 *
 * Un link che non funziona dice PERCHÉ (già usato il…, scaduto il…): il
 * fornitore non ha nessun modo di capirlo da sé, e «pagina non trovata» lo
 * manderebbe a scrivere all'impresa, che scrive allo studio.
 */
class SupplierReleaseUploadController extends Controller
{
    public function __construct(
        private readonly SupplierReleaseService $releases,
        private readonly ClientDocumentService $documents,
        private readonly TenantRuntime $tenants,
    ) {}

    public function show(string $token): Response
    {
        $liberatoria = $this->trova($token);

        return Inertia::render('Public/SupplierRelease', [
            'token' => $token,
            'problem' => $liberatoria?->tokenProblem() ?? ($liberatoria === null ? 'Il link non è valido.' : null),
            'companyName' => $liberatoria?->procurement?->application?->client?->company_name,
            'procurementDescription' => $liberatoria?->procurement?->description,
            'maxKb' => (int) config('finanza.documents.max_file_size_kb', 20480),
        ]);
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $liberatoria = $this->trova($token);

        if ($liberatoria === null) {
            return back()->with('error', 'Il link non è valido.');
        }

        $problema = $liberatoria->tokenProblem();

        if ($problema !== null) {
            return back()->with('error', $problema);
        }

        $maxKb = (int) config('finanza.documents.max_file_size_kb', 20480);

        $request->validate([
            'file' => ['required', 'file', 'max:'.$maxKb],
        ], [
            'file.required' => 'Scegliete il file della dichiarazione firmata.',
        ]);

        $acquisto = $liberatoria->procurement;
        $cliente = $acquisto?->application?->client;

        /*
         * L'autore registrato è chi ha generato il link.
         *
         * Il fornitore non ha un utente, e il servizio documenti vuole un
         * autore per l'audit. L'origine `supplier_link` dice che il file non
         * l'ha caricato quella persona: è arrivato dal link che ha mandato.
         */
        $autore = $liberatoria->created_by === null ? null : User::query()->find($liberatoria->created_by);
        $tipo = DocumentType::query()->where('code', 'liberatoria_fornitore')->first();

        if ($cliente === null || $autore === null || $tipo === null) {
            return back()->with('error', 'Il caricamento non è disponibile per questo link: scrivete all\'impresa che ve l\'ha mandato.');
        }

        try {
            $this->tenants->forTenant((string) ($liberatoria->tenant_id ?? 'default'), function () use ($request, $cliente, $tipo, $autore, $liberatoria, $acquisto): void {
                $documento = $this->documents->store(
                    client: $cliente,
                    type: $tipo,
                    file: $request->file('file'),
                    data: [
                        'title' => 'Liberatoria firmata — '.$acquisto->description,
                        'notes' => 'Caricata dal fornitore con il link monouso.',
                    ],
                    actor: $autore,
                    source: ClientDocument::SOURCE_SUPPLIER_LINK,
                );

                $this->releases->receive($liberatoria, $documento, daLink: true);
            });
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Grazie: la dichiarazione è arrivata. Non serve fare altro.');
    }

    private function trova(string $token): ?SupplierRelease
    {
        if (strlen($token) !== 64) {
            return null;
        }

        /*
         * Prima lo studio, poi la riga dentro il suo contesto.
         *
         * Non c'è un utente da cui ricavare lo studio: lo dice la liberatoria.
         * Caricare acquisto, pratica e azienda FUORI dal contesto dello studio
         * li farebbe filtrare sullo studio di default, e su una piattaforma con
         * più studi il fornitore vedrebbe una pagina vuota.
         */
        $tenant = SupplierRelease::withoutTenancy()
            ->where('upload_token', $token)
            ->value('tenant_id');

        if ($tenant === null) {
            return null;
        }

        return $this->tenants->forTenant((string) $tenant, fn (): ?SupplierRelease => SupplierRelease::query()
            ->with('procurement.application.client')
            ->where('upload_token', $token)
            ->first());
    }
}
