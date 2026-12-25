<?php

namespace App\Jobs;

use App\Models\GrantDocumentChange;
use App\Services\Notifications\DocumentChangeNotice;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Avvisa i clienti di una modifica ai documenti del bando, una volta sola.
 *
 * Può ripartire quante volte serve: ogni avviso ha una chiave per modifica,
 * cliente e persona, quindi chi l'ha già ricevuto non ne riceve un altro.
 */
class NotifyDocumentChanges implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly string $batch, public readonly bool $email) {}

    public function handle(DocumentChangeNotice $notice, TenantRuntime $tenants): void
    {
        $tenant = GrantDocumentChange::query()->withoutGlobalScopes()->where('batch', $this->batch)->value('tenant_id');

        if ($tenant !== null) {
            $tenants->forTenant($tenant, fn () => $notice->send($this->batch, $this->email));
        }
    }
}
