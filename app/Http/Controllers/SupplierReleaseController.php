<?php

namespace App\Http\Controllers;

use App\Mail\SupplierReleaseRequestMail;
use App\Models\ClientDocument;
use App\Models\GrantApplication;
use App\Models\Procurement;
use App\Models\SupplierRelease;
use App\Services\Grants\SupplierReleaseExporter;
use App\Services\Grants\SupplierReleaseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/**
 * La liberatoria del fornitore, dal dossier dell'acquisto.
 *
 * Il ciclo: si apre, si scarica o si manda il facsimile con il link monouso,
 * arriva il documento firmato (dal link o caricato dallo studio), si verifica
 * o si rifiuta con il motivo. Le regole stanno in SupplierReleaseService;
 * qui si collegano alla pagina.
 */
class SupplierReleaseController extends Controller
{
    public function __construct(
        private readonly SupplierReleaseService $releases,
        private readonly SupplierReleaseExporter $exporter,
    ) {}

    public function open(Request $request, GrantApplication $grantApplication, Procurement $procurement): RedirectResponse
    {
        $this->autorizza($grantApplication, $procurement, 'update');

        $this->releases->open($procurement, $request->user());

        return back()->with('success', 'Liberatoria aperta: ora puoi scaricare o mandare il facsimile.');
    }

    public function facsimile(GrantApplication $grantApplication, Procurement $procurement): Response
    {
        $this->autorizza($grantApplication, $procurement, 'view');

        $liberatoria = $this->liberatoria($procurement);

        return response($this->exporter->pdf($liberatoria), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->exporter->filename($liberatoria).'"',
        ]);
    }

    public function send(Request $request, GrantApplication $grantApplication, Procurement $procurement): RedirectResponse
    {
        $this->autorizza($grantApplication, $procurement, 'update');

        $dati = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ], [
            'email.required' => 'Serve l\'indirizzo del fornitore.',
            'email.email' => 'L\'indirizzo del fornitore non sembra valido.',
        ]);

        $liberatoria = $this->releases->issueUploadLink($this->liberatoria($procurement));

        /*
         * Prima si spedisce, poi si segna «inviata».
         *
         * Al contrario, un errore del server di posta lascerebbe la
         * liberatoria «inviata» al fornitore che non ha ricevuto niente, e
         * nessuno la solleciterebbe.
         */
        try {
            Mail::to($dati['email'])->send(new SupplierReleaseRequestMail(
                $liberatoria,
                route('supplier-release.upload', $liberatoria->upload_token),
                $this->exporter->pdf($liberatoria),
                $this->exporter->filename($liberatoria),
            ));
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', 'L\'email non è partita: la liberatoria NON risulta inviata. Riprova o scarica il facsimile e mandalo a mano.');
        }

        try {
            $this->releases->markSent($liberatoria, $dati['email']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Facsimile mandato al fornitore, con il link per rimandarlo firmato.');
    }

    public function receive(Request $request, GrantApplication $grantApplication, Procurement $procurement): RedirectResponse
    {
        $this->autorizza($grantApplication, $procurement, 'update');

        $dati = $request->validate(['client_document_id' => ['required', 'integer']]);

        $documento = ClientDocument::query()
            ->where('client_id', $grantApplication->client_id)
            ->find($dati['client_document_id']);

        if ($documento === null) {
            return back()->with('error', 'Documento non trovato fra quelli dell\'azienda.');
        }

        try {
            $this->releases->receive($this->liberatoria($procurement), $documento);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Liberatoria firmata registrata: ora va verificata.');
    }

    public function verify(Request $request, GrantApplication $grantApplication, Procurement $procurement): RedirectResponse
    {
        $this->autorizza($grantApplication, $procurement, 'update');

        try {
            $this->releases->verify($this->liberatoria($procurement), $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Liberatoria verificata.');
    }

    public function reject(Request $request, GrantApplication $grantApplication, Procurement $procurement): RedirectResponse
    {
        $this->autorizza($grantApplication, $procurement, 'update');

        $dati = $request->validate(['reason' => ['required', 'string', 'max:1000']], [
            'reason.required' => 'Serve il motivo: senza, il fornitore rimanderebbe lo stesso file.',
        ]);

        try {
            $this->releases->reject($this->liberatoria($procurement), $request->user(), $dati['reason']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Liberatoria rifiutata, con il motivo.');
    }

    private function autorizza(GrantApplication $pratica, Procurement $acquisto, string $abilita): void
    {
        Gate::authorize($abilita, $pratica);

        // 404 e non 403: dire «esiste ma non è tuo» conferma che esiste.
        abort_unless((int) $acquisto->grant_application_id === (int) $pratica->id, 404);
    }

    private function liberatoria(Procurement $acquisto): SupplierRelease
    {
        $liberatoria = SupplierRelease::query()->where('procurement_id', $acquisto->id)->first();

        abort_if($liberatoria === null, 404, 'Per questo acquisto la liberatoria non è ancora stata aperta.');

        return $liberatoria;
    }
}
