<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\NormalizesItalianInput;
use App\Models\Client;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Models\User;
use App\Rules\FourDigitYear;
use App\Rules\InOwnCatalogue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Validazione della pratica.
 *
 * Lo `status` NON è fra i campi accettati: si cambia solo attraverso le
 * transizioni, che hanno le precondizioni. Accettarlo qui permetterebbe di
 * portare una pratica a «presentata» senza i documenti obbligatori, aggirando
 * la state machine da un form.
 */
class StoreGrantApplicationRequest extends FormRequest
{
    use NormalizesItalianInput;

    /**
     * I cinque importi di una pratica.
     *
     * @var array<int, string>
     */
    private const MONEY_FIELDS = [
        'planned_investment_amount',
        'admitted_investment_amount',
        'requested_aid_amount',
        'granted_aid_amount',
        'disbursed_aid_amount',
    ];

    public function authorize(): bool
    {
        // L'autorizzazione vera è sulla rotta (policy GrantApplication).
        return true;
    }

    /**
     * Gli importi arrivano come li ha scritti l'operatore: all'italiana
     * («180.000,50»), con l'euro, con gli spazi. Si normalizzano qui, prima
     * della regola `numeric`, con la stessa logica dell'anteprima nel form.
     */
    protected function prepareForValidation(): void
    {
        $this->normalizeMoneyInput(self::MONEY_FIELDS);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'grant_program_id' => ['required', 'integer', new InOwnCatalogue],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],

            'code' => ['nullable', 'string', 'max:255'],
            'cup' => ['nullable', 'string', 'max:50'],
            'cig' => ['nullable', 'string', 'max:50'],
            'requires_cup_in_invoice' => ['nullable', 'boolean'],
            'requires_cup_in_payment_reason' => ['nullable', 'boolean'],
            'requires_cig' => ['nullable', 'boolean'],
            'protocol_number' => ['nullable', 'string', 'max:255'],
            'owner_user_id' => ['nullable', 'integer', 'exists:users,id'],

            'requested_at' => ['nullable', 'date', new FourDigitYear],
            'submitted_at' => ['nullable', 'date', new FourDigitYear],
            'granted_at' => ['nullable', 'date', new FourDigitYear],
            'investment_start_date' => ['nullable', 'date', new FourDigitYear],
            'investment_end_date' => ['nullable', 'date', new FourDigitYear],
            'interim_report_due_date' => ['nullable', 'date', new FourDigitYear],
            'final_reporting_due_date' => ['nullable', 'date', new FourDigitYear],

            'planned_investment_amount' => ['nullable', 'numeric', 'min:0'],
            'admitted_investment_amount' => ['nullable', 'numeric', 'min:0'],
            'requested_aid_amount' => ['nullable', 'numeric', 'min:0'],
            'granted_aid_amount' => ['nullable', 'numeric', 'min:0'],
            'disbursed_aid_amount' => ['nullable', 'numeric', 'min:0'],

            'internal_notes' => ['nullable', 'string', 'max:10000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->validateDateOrder($validator);
            $this->validateAmountOrder($validator);
            $this->validateProjectBelongsToClient($validator);
            $this->validateOwnerSameTenant($validator);
            $this->validateProgramSameTenant($validator);
        });
    }

    /**
     * Le date fuori ordine producono scadenze impossibili, e le scadenze
     * impossibili generano avvisi che nessuno sa interpretare.
     */
    private function validateDateOrder(Validator $validator): void
    {
        $pairs = [
            ['requested_at', 'submitted_at', 'La presentazione non può precedere la richiesta.'],
            ['submitted_at', 'granted_at', 'La concessione non può precedere la presentazione.'],
            ['investment_start_date', 'investment_end_date', 'La fine dell\'investimento non può precedere l\'inizio.'],
        ];

        foreach ($pairs as [$earlier, $later, $message]) {
            $from = $this->input($earlier);
            $to = $this->input($later);

            if (is_string($from) && is_string($to) && $from !== '' && $to !== '' && $to < $from) {
                $validator->errors()->add($later, $message);
            }
        }
    }

    /**
     * Un'agevolazione concessa superiore a quella richiesta è quasi sempre un
     * errore di battitura, e falserebbe il calcolo del plafond de minimis.
     */
    private function validateAmountOrder(Validator $validator): void
    {
        $requested = $this->input('requested_aid_amount');
        $granted = $this->input('granted_aid_amount');
        $disbursed = $this->input('disbursed_aid_amount');

        if (is_numeric($requested) && is_numeric($granted) && (float) $granted > (float) $requested) {
            $validator->errors()->add(
                'granted_aid_amount',
                'L\'agevolazione concessa risulta superiore a quella richiesta: verifica gli importi.'
            );
        }

        if (is_numeric($granted) && is_numeric($disbursed) && (float) $disbursed > (float) $granted) {
            $validator->errors()->add(
                'disbursed_aid_amount',
                'L\'importo erogato risulta superiore a quello concesso: verifica gli importi.'
            );
        }
    }

    /**
     * Il responsabile dev'essere del vostro studio.
     *
     * Nominarne uno di un altro studio lo lascerebbe senza accesso al cliente
     * (grantClientAccess lo nega fra studi diversi): una pratica con un
     * responsabile che non la può aprire. Come per le lavorazioni, si rifiuta.
     */
    private function validateOwnerSameTenant(Validator $validator): void
    {
        $ownerId = $this->input('owner_user_id');
        $clientId = $this->input('client_id');

        if (! is_numeric($ownerId) || ! is_numeric($clientId)) {
            return;
        }

        $clientTenant = Client::query()->withoutGlobalScopes()->whereKey((int) $clientId)->value('tenant_id');
        $ownerTenant = User::query()->withoutGlobalScopes()->whereKey((int) $ownerId)->value('tenant_id');

        if ($clientTenant !== null && $ownerTenant !== null && $ownerTenant !== $clientTenant) {
            $validator->errors()->add(
                'owner_user_id',
                'Il responsabile dev\'essere una persona del vostro studio.'
            );
        }
    }

    /**
     * Il bando dev'essere nel catalogo dello studio dell'azienda.
     *
     * `InOwnCatalogue` non basta per il superadmin, che vede tutti i cataloghi.
     */
    private function validateProgramSameTenant(Validator $validator): void
    {
        $clientId = $this->input('client_id');
        $programId = $this->input('grant_program_id');

        if (! is_numeric($clientId) || ! is_numeric($programId)) {
            return;
        }

        $clientTenant = Client::query()->withoutGlobalScopes()->whereKey((int) $clientId)->value('tenant_id');
        $programTenant = GrantProgram::withoutTenancy()->whereKey((int) $programId)->value('tenant_id');

        if ($clientTenant !== null && $programTenant !== null && $clientTenant !== $programTenant) {
            $validator->errors()->add('grant_program_id', 'Il bando è nel catalogo di un altro studio.');
        }
    }

    /**
     * Collegare la pratica alla commessa di un ALTRO cliente mescolerebbe i
     * dati di due aziende: è il tipo di errore che l'isolamento fra clienti
     * esiste per impedire.
     */
    private function validateProjectBelongsToClient(Validator $validator): void
    {
        $projectId = $this->input('project_id');
        $clientId = $this->input('client_id');

        if (! is_numeric($projectId) || ! is_numeric($clientId)) {
            return;
        }

        $projectClientId = Project::query()
            ->whereKey((int) $projectId)
            ->value('client_id');

        if ($projectClientId !== null && (int) $projectClientId !== (int) $clientId) {
            $validator->errors()->add(
                'project_id',
                'La commessa selezionata appartiene a un\'altra azienda.'
            );
        }
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'client_id' => 'azienda',
            'grant_program_id' => 'bando',
            'project_id' => 'commessa',
            'owner_user_id' => 'responsabile interno',
            'planned_investment_amount' => 'investimento previsto',
            'requested_aid_amount' => 'agevolazione richiesta',
            'granted_aid_amount' => 'agevolazione concessa',
            'disbursed_aid_amount' => 'importo erogato',
        ];
    }
}
