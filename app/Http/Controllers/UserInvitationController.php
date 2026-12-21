<?php

namespace App\Http\Controllers;

use App\Enums\ClientSubRole;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\Hub\HubClient;
use App\Services\Users\UserProvisioningService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Gestione degli inviti da parte dell'admin.
 * La registrazione pubblica è disattivata: questa è l'unica via d'ingresso
 * per i clienti, insieme alla creazione diretta dello staff da UserController.
 */
class UserInvitationController extends Controller
{
    public function store(Request $request, UserProvisioningService $provisioning)
    {
        $this->authorize('create', User::class);

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            // Stesso limite della creazione diretta: l'invito non è una
            // scorciatoia per creare un superadmin.
            'role' => [
                'required',
                Rule::in(UserRole::assignableValuesFor($request->user()?->role)),
            ],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'client_sub_role' => ['nullable', Rule::in(array_column(ClientSubRole::cases(), 'value'))],
        ]);

        $role = UserRole::from($validated['role']);

        // Con l'accesso dall'hub FIANCA lo staff (l'organizzazione) vive
        // sull'hub e si crea dal cruscotto FIANCA; da Growth si invitano solo i
        // clienti finali, che nell'hub non ci stanno. La porta locale (invito,
        // accettazione, login) resta aperta per il solo ruolo client: vedi
        // routes/auth.php e EnsureHubSession.
        if (config('fianca.hub.accesso') && $role !== UserRole::Client) {
            return back()->with('error', 'Con l\'accesso FIANCA lo staff si invita dal cruscotto ('
                .HubClient::pagina('cruscotto/persone').'): al primo accesso compare qui. Da Growth inviti i clienti finali.');
        }

        if ($role === UserRole::Client && blank($validated['client_id'] ?? null)) {
            return back()->withErrors([
                'client_id' => 'Per un utente cliente serve indicare l\'azienda.',
            ]);
        }

        // L'azienda dev'essere dello studio di chi invita: `exists:clients,id`
        // da solo non lo garantisce (gira senza il filtro di studio). Si
        // confrontano i tenant in modo esplicito, così il controllo tiene
        // anche dove il filtro di studio non è attivo; il superadmin, che vede
        // tutti gli studi, fa eccezione.
        if ($role === UserRole::Client && filled($validated['client_id'] ?? null)) {
            $actor = $request->user();
            $azienda = Client::withoutGlobalScopes()->whereKey($validated['client_id'])->first();

            $ammessa = $azienda !== null
                && ($actor?->isSuperadmin() || $azienda->tenant_id === $actor?->tenant_id);

            if (! $ammessa) {
                return back()->withErrors([
                    'client_id' => 'L\'azienda scelta non esiste o è di un altro studio.',
                ]);
            }
        }

        // Un utente già attivo non si invita: si modifica dalla scheda utente.
        // Unica eccezione: un cliente locale dello stesso studio può ricevere un
        // nuovo invito per rimettere la password dimenticata — con l'hub acceso
        // non c'è un reset locale, e questa è la sua strada di rientro. Lo
        // studio dev'essere lo stesso: non si tocca il cliente di un altro.
        $existing = User::withoutGlobalScopes()->where('email', $validated['email'])->first();
        $recuperoCliente = false;
        if ($existing !== null && $existing->hasRole()) {
            $recuperoCliente = config('fianca.hub.accesso')
                && $existing->isLocalClient()
                && $existing->tenant_id === $request->user()?->tenant_id;

            if (! $recuperoCliente) {
                return back()->withErrors([
                    'email' => 'Esiste già un utente attivo con questa email.',
                ]);
            }
        }

        // Un invito vive di email: in modalità "solo log" il link finirebbe nel
        // file di log e non arriverebbe al cliente. Meglio fermarsi prima di
        // creare la riga, con un messaggio chiaro, che far credere di aver
        // spedito. (SettingsController fa lo stesso sulla prova d'invio.)
        if (config('mail.default') === 'log') {
            return back()->with('error', 'Configura prima l\'invio email in Configurazioni: ora i messaggi restano nel log e l\'invito non arriverebbe al cliente.');
        }

        $provisioning->invite(
            email: $validated['email'],
            role: $role,
            actor: $request->user(),
            clientId: $validated['client_id'] ?? null,
            clientSubRole: filled($validated['client_sub_role'] ?? null)
                ? ClientSubRole::from($validated['client_sub_role'])
                : null,
        );

        // Il re-invito a chi ha già un accesso serve SOLO a rifare la password:
        // l'azienda eventualmente scelta qui non si aggiunge (l'accettazione
        // conserva le aziende del cliente). Si dice, così nessuno crede di aver
        // collegato un'azienda nuova con l'invito.
        if ($recuperoCliente) {
            return back()->with('success', 'Ha già un accesso: questo invito serve solo a rifargli la password. Per aggiungere un\'azienda, usa Modifica.');
        }

        return back()->with('success', 'Invito inviato a '.$validated['email'].'.');
    }

    public function resend(Request $request, UserInvitation $invitation, UserProvisioningService $provisioning)
    {
        $this->authorize('create', User::class);

        // Con l'accesso dall'hub non si rispedisce un vecchio invito dello
        // staff: quelle persone si gestiscono dal cruscotto FIANCA.
        if (config('fianca.hub.accesso') && $invitation->role !== UserRole::Client) {
            return back()->with('error', 'Con l\'accesso FIANCA lo staff si gestisce dal cruscotto FIANCA.');
        }

        if ($invitation->isAccepted()) {
            return back()->with('error', 'Invito già accettato: non va rinviato.');
        }

        if (config('mail.default') === 'log') {
            return back()->with('error', 'Configura prima l\'invio email in Configurazioni: ora i messaggi restano nel log e l\'invito non arriverebbe al cliente.');
        }

        // `invite` revoca i pendenti per la stessa email e ne crea uno nuovo:
        // il link precedente smette di funzionare.
        $provisioning->invite(
            email: $invitation->email,
            role: $invitation->role,
            actor: $request->user(),
            clientId: $invitation->client_id,
            clientSubRole: $invitation->client_sub_role,
        );

        return back()->with('success', 'Nuovo invito inviato a '.$invitation->email.'.');
    }

    public function destroy(UserInvitation $invitation, UserProvisioningService $provisioning)
    {
        $this->authorize('create', User::class);

        if ($invitation->isAccepted()) {
            return back()->with('error', 'Invito già accettato: non si può annullare.');
        }

        $provisioning->revoke($invitation);

        return back()->with('success', 'Invito annullato.');
    }
}
