<?php

namespace App\Services\Signatures;

use App\Enums\AuditAction;
use App\Models\ClientDocument;
use App\Models\Delegation;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\SignatureAsset;
use App\Models\SignatureUsage;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Grants\InvestmentPlanExporter;
use App\Services\Grants\InvestmentPlanService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Timbro e firma su un modulo generato dalla piattaforma.
 *
 * È il secondo uso autorizzato dal parere, e passa da QUATTRO condizioni,
 * tutte insieme:
 *
 * 1. il **permesso dedicato** dell'operatore (`signature.use`): non basta
 *    essere editor, e nemmeno admin;
 * 2. una **delega in vigore** dell'impresa che autorizzi ESPLICITAMENTE l'uso
 *    di timbro e firma e nomini proprio quell'operatore;
 * 3. la **conferma esplicita** di chi applica, per ogni uso: non esiste
 *    un'applicazione automatica né in blocco;
 * 4. un **modulo generato dalla piattaforma**: non si timbra un PDF caricato
 *    da fuori, di cui la piattaforma non conosce il contenuto.
 *
 * Ogni uso si registra (chi, quando, quale modulo, quale delega, la conferma) e
 * il documento prodotto ha un'origine sua, che lo tiene fuori dall'archivio
 * dell'impresa: dentro c'è l'immagine del timbro, e da un PDF si estrae.
 */
class SignedModuleService
{
    public const MODULE_PLAN = 'piano_investimenti';

    /** @var array<string, string> */
    public const MODULES = [
        self::MODULE_PLAN => 'Piano degli investimenti (su carta intestata)',
    ];

    public function __construct(
        private readonly SignatureVault $vault,
        private readonly InvestmentPlanService $plans,
        private readonly InvestmentPlanExporter $exporter,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Le deleghe dell'impresa con cui QUESTO operatore può applicare.
     *
     * @return array<int, array<string, mixed>>
     */
    public function usableDelegations(GrantApplication $pratica, User $operatore): array
    {
        return Delegation::query()
            ->where('client_id', $pratica->client_id)
            ->where('covers_signature_use', true)
            ->where('agent_user_id', $operatore->id)
            ->where(fn ($q) => $q->whereNull('grant_application_id')->orWhere('grant_application_id', $pratica->id))
            ->get()
            ->filter(fn (Delegation $d): bool => $d->isInForce())
            ->map(fn (Delegation $d): array => [
                'id' => $d->id,
                'label' => sprintf('%s → %s%s', $d->grantor_name, $d->agent_name, $d->valid_to ? ' (fino al '.$d->valid_to->format('d/m/Y').')' : ''),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $tipi  'timbro' e/o 'firma'
     */
    public function apply(
        GrantApplication $pratica,
        string $modulo,
        Delegation $delega,
        array $tipi,
        User $operatore,
        bool $confermato,
    ): ClientDocument {
        if (! $this->vault->enabled()) {
            throw new RuntimeException('La gestione di timbri e firme non è attiva.');
        }

        // 1. Il permesso dedicato.
        if (! Gate::forUser($operatore)->allows('signature.use')) {
            throw new RuntimeException('Non hai il permesso dedicato all\'uso di timbri e firme dei clienti.');
        }

        // 4. Solo moduli generati dalla piattaforma.
        if (! array_key_exists($modulo, self::MODULES)) {
            throw new RuntimeException('Timbro e firma si applicano solo ai moduli generati dalla piattaforma.');
        }

        // 2. La delega: dell'impresa, esplicita sull'uso, intestata all'operatore, in vigore.
        $problema = match (true) {
            (int) $delega->client_id !== (int) $pratica->client_id => 'La delega è di un\'altra impresa.',
            $delega->grant_application_id !== null && (int) $delega->grant_application_id !== (int) $pratica->id => 'La delega riguarda un\'altra pratica.',
            ! $delega->covers_signature_use => 'La delega non autorizza l\'uso di timbro e firma.',
            (int) $delega->agent_user_id !== (int) $operatore->id => 'La delega non è intestata a te: la può usare solo chi vi è nominato.',
            default => $delega->problem(),
        };

        if ($problema !== null) {
            throw new RuntimeException('Delega non utilizzabile: '.$problema);
        }

        // 3. La conferma esplicita.
        if (! $confermato) {
            throw new RuntimeException('Serve la conferma esplicita: timbro e firma non si applicano senza.');
        }

        $tipi = array_values(array_intersect(array_keys(SignatureAsset::KINDS), $tipi));

        if ($tipi === []) {
            throw new RuntimeException('Scegli che cosa applicare: timbro, firma o entrambi.');
        }

        $asset = [];

        foreach ($tipi as $tipo) {
            $attivo = SignatureAsset::query()
                ->where('client_id', $pratica->client_id)
                ->where('kind', $tipo)
                ->whereNull('revoked_at')
                ->latest('id')
                ->first();

            if ($attivo === null) {
                throw new RuntimeException(sprintf('L\'impresa non ha un %s attivo in archivio.', mb_strtolower(SignatureAsset::KINDS[$tipo])));
            }

            $asset[$tipo] = $attivo;
        }

        $versione = $this->plans->currentVersion($pratica);

        if ($versione === null) {
            throw new RuntimeException('La pratica non ha un piano confermato da cui generare il modulo.');
        }

        $adesso = Carbon::now();

        $segni = [
            'applied_by' => $operatore->name,
            'applied_at' => $adesso->format('d/m/Y H:i'),
            'grantor' => $delega->grantor_name,
            'delegation_id' => $delega->id,
        ];

        foreach ($asset as $tipo => $a) {
            $segni[$tipo] = $this->vault->dataUri($a, $operatore, 'modulo '.$modulo.' pratica '.$pratica->id);
        }

        $pdf = $this->exporter->pdf($versione, $operatore, $segni);

        return DB::transaction(function () use ($pratica, $modulo, $delega, $asset, $operatore, $adesso, $pdf): ClientDocument {
            $disco = (string) config('finanza.documents.disk', 'local');
            $percorso = sprintf('private/clients/%d/moduli-firmati/%s.pdf', $pratica->client_id, Str::ulid());
            Storage::disk($disco)->put($percorso, $pdf);

            $documento = ClientDocument::query()->create([
                'tenant_id' => $pratica->tenant_id ?? 'default',
                'client_id' => $pratica->client_id,
                'document_type_id' => DocumentType::query()->where('code', 'altro')->value('id'),
                'title' => sprintf('%s — con timbro e firma (%s)', self::MODULES[$modulo], $adesso->format('d/m/Y')),
                'version' => 1,
                'is_current' => true,
                'disk' => $disco,
                'path' => $percorso,
                'original_filename' => 'modulo-firmato-'.$pratica->id.'.pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => strlen($pdf),
                'file_hash' => hash('sha256', $pdf),
                'source' => ClientDocument::SOURCE_SIGNED_MODULE,
                'uploaded_by' => $operatore->id,
                'verification_status' => ClientDocument::VERIFICATION_PENDING,
                'notes' => sprintf('Timbro/firma applicati da %s in base alla delega n. %d.', $operatore->name, $delega->id),
            ]);

            foreach ($asset as $a) {
                SignatureUsage::query()->create([
                    'tenant_id' => $pratica->tenant_id ?? 'default',
                    'signature_asset_id' => $a->id,
                    'delegation_id' => $delega->id,
                    'grant_application_id' => $pratica->id,
                    'module' => $modulo,
                    'output_document_id' => $documento->id,
                    'used_by' => $operatore->id,
                    'used_at' => $adesso,
                    'confirmation' => sprintf(
                        '%s ha confermato di apporre %s su «%s» in base alla delega n. %d.',
                        $operatore->name,
                        mb_strtolower($a->kindLabel()),
                        self::MODULES[$modulo],
                        $delega->id
                    ),
                ]);
            }

            $this->audit->log(AuditAction::SignatureApplied, $documento, [
                'module' => $modulo,
                'delegation_id' => $delega->id,
                'kinds' => array_keys($asset),
                'grant_application_id' => $pratica->id,
            ], $operatore, $pratica->client_id);

            return $documento;
        });
    }
}
