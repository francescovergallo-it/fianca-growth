<?php

namespace App\Jobs;

use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Services\Drive\DriveFolderProvisioner;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Crea l'archivio su Drive di un'azienda, commessa o pratica appena nata.
 *
 * In coda: creare quindici cartelle sono quindici chiamate a Google, e farle
 * dentro la richiesta che salva una scheda significherebbe far aspettare
 * l'operatore un servizio esterno per vedere il proprio salvataggio — e che un
 * Drive lento faccia fallire il salvataggio.
 *
 * **Un errore non si propaga.** Se le cartelle non si creano, il record resta
 * valido: i documenti si possono ancora caricare altrove e la struttura si
 * rifà con `fianca:drive-provision --apply`, che è idempotente. Far fallire il
 * job in loop su un Drive mal configurato produrrebbe solo rumore.
 */
class ProvisionDriveFolders implements ShouldQueue
{
    use Queueable;

    public const TARGET_CLIENT = 'client';

    public const TARGET_PROJECT = 'project';

    public const TARGET_APPLICATION = 'application';

    public const TARGET_PROGRAM = 'program';

    /**
     * Un tentativo solo.
     *
     * Quasi tutti gli errori qui sono di configurazione — service account non
     * membro del Drive, permesso di sola lettura — e non migliorano
     * riprovando. Il comando a mano resta la via per rifarlo quando il
     * problema è risolto.
     */
    public int $tries = 1;

    public function __construct(
        public readonly string $target,
        public readonly int $modelId,
    ) {}

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        /*
         * Un solo job per record.
         *
         * Due in parallelo sulla stessa azienda proverebbero a creare le
         * stesse cartelle: il vincolo unico su `drive_folders` impedirebbe la
         * doppia riga, ma su Drive resterebbero due cartelle omonime — e da
         * quel momento il provisioning si ferma, perché davanti a due omonime
         * non sceglie.
         */
        return [
            (new WithoutOverlapping('drive-provision:'.$this->target.':'.$this->modelId))
                ->dontRelease()
                ->expireAfter(600),
        ];
    }

    public function handle(DriveFolderProvisioner $provisioner, TenantRuntime $tenants): void
    {
        $tenantId = match ($this->target) {
            self::TARGET_CLIENT => Client::withoutTenancy()->whereKey($this->modelId)->value('tenant_id'),
            self::TARGET_PROJECT => Project::withoutTenancy()->whereKey($this->modelId)->value('tenant_id'),
            self::TARGET_APPLICATION => GrantApplication::withoutTenancy()->whereKey($this->modelId)->value('tenant_id'),
            self::TARGET_PROGRAM => GrantProgram::withoutTenancy()->whereKey($this->modelId)->value('tenant_id'),
            default => null,
        };

        // Record sparito fra l'accodamento e l'esecuzione: non è un errore.
        if ($tenantId === null) {
            return;
        }

        // In coda non c'è uno studio corrente: senza dirlo, l'archivio di
        // ogni studio nascerebbe nel Drive della piattaforma.
        $tenants->forTenant((string) $tenantId, fn () => $this->provision($provisioner));
    }

    private function provision(DriveFolderProvisioner $provisioner): void
    {
        if (self::problem($provisioner, $this->target) !== null) {
            return;
        }

        try {
            match ($this->target) {
                self::TARGET_CLIENT => $this->client($provisioner),
                self::TARGET_PROJECT => $this->project($provisioner),
                self::TARGET_APPLICATION => $this->application($provisioner),
                self::TARGET_PROGRAM => $this->program($provisioner),
                default => null,
            };
        } catch (Throwable $exception) {
            Log::warning('[Drive] Archivio non predisposto.', [
                'target' => $this->target,
                'id' => $this->modelId,
                'motivo' => $exception->getMessage(),
            ]);
        }
    }

    private function client(DriveFolderProvisioner $provisioner): void
    {
        $model = Client::query()->find($this->modelId);

        // Record sparito fra l'accodamento e l'esecuzione: non è un errore.
        $model === null ?: $provisioner->ensureForClient($model);
    }

    private function project(DriveFolderProvisioner $provisioner): void
    {
        $model = Project::query()->with('client')->find($this->modelId);

        $model === null ?: $provisioner->ensureForProject($model);
    }

    private function application(DriveFolderProvisioner $provisioner): void
    {
        $model = GrantApplication::query()->with(['client', 'program:id,name'])->find($this->modelId);

        $model === null ?: $provisioner->ensureForApplication($model);
    }

    private function program(DriveFolderProvisioner $provisioner): void
    {
        $model = GrantProgram::query()->find($this->modelId);

        $model === null ?: $provisioner->ensureForProgram($model);
    }

    /**
     * Accoda, se l'archivio su Drive è configurato.
     *
     * Metodo statico perché è così che lo chiamano i punti di creazione: una
     * riga, con la verifica dentro. Senza, ogni chiamante dovrebbe ricordarsi
     * di controllare, e una coda piena di job che non fanno niente nasconde
     * quelli che contano.
     */
    public static function queueFor(string $target, int $modelId): void
    {
        if (self::problem(app(DriveFolderProvisioner::class), $target) !== null) {
            return;
        }

        self::dispatch($target, $modelId)->afterCommit();
    }

    private static function problem(DriveFolderProvisioner $provisioner, string $target): ?string
    {
        return $target === self::TARGET_PROGRAM ? $provisioner->readinessProblem() : $provisioner->clientDocumentsProblem();
    }
}
