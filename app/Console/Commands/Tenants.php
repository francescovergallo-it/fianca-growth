<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gli studi: elenco, creazione, sospensione, controllo di integrità.
 *
 * Da riga di comando e non da interfaccia perché creare uno studio è un atto
 * commerciale, non operativo: lo fa chi gestisce la piattaforma, e finché
 * sono pochi l'interfaccia sarebbe una pagina che si apre una volta l'anno.
 *
 * Il controllo di integrità è la parte che conta nel tempo. La chiave esterna
 * sta solo su `users`: sulle altre ventisei tabelle un `tenant_id` orfano non
 * viene rifiutato dal database, e una riga con un tenant inesistente
 * **scompare** senza errori — il filtro non la trova e nessuno la cerca.
 */
#[Signature('fianca:tenants
    {--create= : Crea uno studio con questo nome}
    {--id= : Identificatore dello studio (default: dal nome)}
    {--suspend= : Sospende l\'accesso dello studio indicato}
    {--activate= : Riattiva lo studio indicato}
    {--check : Verifica che ogni tenant_id in uso corrisponda a uno studio esistente}')]
#[Description('Elenca e gestisce gli studi (tenant) della piattaforma')]
class Tenants extends Command
{
    /** Le tabelle con `tenant_id`, per il controllo di integrità. */
    private const TENANT_TABLES = [
        'ai_interactions', 'alerts', 'assistant_conversations', 'assistant_messages',
        'client_area_text_acceptances', 'client_area_texts', 'client_documents',
        'client_financials', 'client_needs', 'client_notes', 'client_notifications',
        'client_onboardings', 'client_state_aids', 'clients', 'drive_copies',
        'drive_folders', 'expenses', 'grant_applications', 'grant_opportunities',
        'grant_program_documents', 'grant_program_fields', 'grant_program_readings', 'grant_reports',
        'notion_import_logs', 'notion_sync_links', 'projects', 'project_phases',
        'suppliers', 'technology_partners', 'telegram_links', 'time_entries', 'users',
    ];

    public function handle(): int
    {
        if ($this->option('check')) {
            return $this->check();
        }

        if (filled($this->option('create'))) {
            return $this->create();
        }

        if (filled($this->option('suspend'))) {
            return $this->setActive((string) $this->option('suspend'), false);
        }

        if (filled($this->option('activate'))) {
            return $this->setActive((string) $this->option('activate'), true);
        }

        return $this->listTenants();
    }

    private function listTenants(): int
    {
        $tenants = Tenant::query()->orderBy('id')->get();

        if ($tenants->isEmpty()) {
            $this->warn('Nessuno studio in tabella. La migrazione dovrebbe averne creato uno.');

            return self::FAILURE;
        }

        $righe = $tenants->map(fn (Tenant $tenant): array => [
            $tenant->id,
            $tenant->name,
            $tenant->is_active ? 'attivo' : 'SOSPESO',
            (string) User::query()->where('tenant_id', $tenant->id)->count(),
            (string) DB::table('clients')->where('tenant_id', $tenant->id)->count(),
        ])->all();

        $this->table(['Id', 'Nome', 'Stato', 'Utenti', 'Aziende'], $righe);
        $this->line('');
        $this->line('Per creare: --create="Nome dello studio". Per sospendere: --suspend=id.');

        return self::SUCCESS;
    }

    private function create(): int
    {
        $nome = (string) $this->option('create');
        $id = filled($this->option('id'))
            ? Tenant::normalizeId((string) $this->option('id'))
            : Tenant::normalizeId($nome);

        if ($id === '') {
            $this->error('Dal nome non si ricava un identificatore: passalo con --id.');

            return self::FAILURE;
        }

        if (Tenant::query()->whereKey($id)->exists()) {
            $this->error("Lo studio «{$id}» esiste già.");

            return self::FAILURE;
        }

        Tenant::query()->create([
            'id' => $id,
            'name' => $nome,
            'is_active' => true,
        ]);

        $this->info("Studio «{$nome}» creato con identificatore {$id}.");
        $this->line('');
        $this->line('Non ha ancora nessun utente: il primo si crea dal pannello Utenti da');
        $this->line('un superamministratore, che è l\'unico ruolo che vede più di uno studio.');

        return self::SUCCESS;
    }

    private function setActive(string $id, bool $attivo): int
    {
        $tenant = Tenant::query()->whereKey($id)->first();

        if ($tenant === null) {
            $this->error("Nessuno studio con identificatore {$id}.");

            return self::FAILURE;
        }

        if ($tenant->is_active === $attivo) {
            $this->info(sprintf('Lo studio «%s» è già %s.', $tenant->name, $attivo ? 'attivo' : 'sospeso'));

            return self::SUCCESS;
        }

        if (! $attivo) {
            $utenti = User::query()->where('tenant_id', $id)->count();

            $this->warn(sprintf(
                'Sospendendo «%s» i suoi %d utenti non potranno più entrare. I dati restano.',
                $tenant->name,
                $utenti
            ));

            if (! $this->confirm('Procedo?', false)) {
                $this->info('Annullato.');

                return self::SUCCESS;
            }
        }

        $tenant->update(['is_active' => $attivo]);

        $this->info(sprintf('Studio «%s» %s.', $tenant->name, $attivo ? 'riattivato' : 'sospeso'));

        return self::SUCCESS;
    }

    /**
     * Ogni `tenant_id` in uso corrisponde a uno studio esistente?
     */
    private function check(): int
    {
        $validi = Tenant::query()->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $problemi = [];

        foreach (self::TENANT_TABLES as $tabella) {
            if (! DB::getSchemaBuilder()->hasTable($tabella)) {
                continue;
            }

            $usati = DB::table($tabella)
                ->select('tenant_id')
                ->distinct()
                ->pluck('tenant_id')
                ->filter(fn ($id): bool => filled($id))
                ->map(fn ($id): string => (string) $id)
                ->all();

            foreach (array_diff($usati, $validi) as $orfano) {
                $problemi[] = [
                    $tabella,
                    $orfano,
                    (string) DB::table($tabella)->where('tenant_id', $orfano)->count(),
                ];
            }
        }

        if ($problemi === []) {
            $this->info(sprintf(
                'Integrità verificata su %d tabelle: nessun tenant orfano.',
                count(self::TENANT_TABLES)
            ));

            return self::SUCCESS;
        }

        $this->error('Righe con un tenant che non esiste: sono invisibili a tutti.');
        $this->table(['Tabella', 'tenant_id', 'Righe'], $problemi);
        $this->line('');
        $this->line('Si risolve creando lo studio mancante o riassegnando quelle righe.');

        return self::FAILURE;
    }
}
