<?php

namespace App\Http\Controllers\ClientArea;

use App\Http\Controllers\Controller;
use App\Models\ClientAreaText;
use App\Services\ClientArea\ClientAreaTextService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * La guida «Come funziona».
 *
 * I testi li scrive l'amministratore: non sono nel codice, perché le domande
 * che i clienti fanno davvero si scoprono dopo un mese di telefonate, e
 * cambiare una spiegazione non deve richiedere un rilascio.
 *
 * Quando non c'è ancora nessuna sezione pubblicata la pagina non resta vuota:
 * mostra le poche cose che valgono comunque, perché una pagina «Come
 * funziona» vuota è peggio di nessuna pagina.
 */
class GuideController extends Controller
{
    public function __construct(private readonly ClientAreaTextService $texts) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('ClientArea/Guide', [
            'companyName' => $user->client->company_name ?? null,

            'sections' => $this->texts->publishedGuide()
                ->map(fn (ClientAreaText $text): array => [
                    'id' => $text->id,
                    'title' => $text->title,
                    'body' => $text->body,
                ])
                ->values()
                ->all(),

            // Chi contattare quando la guida non basta. Dalla configurazione
            // dello studio, non scritto a mano in una pagina Vue.
            'contacts' => [
                'company' => (string) config('owner_company.display_name', ''),
                'email' => (string) config('owner_company.email', ''),
                'pec' => (string) config('owner_company.pec', ''),
            ],
        ]);
    }
}
