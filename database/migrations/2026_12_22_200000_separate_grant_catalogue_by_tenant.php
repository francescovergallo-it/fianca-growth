<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ogni studio ha il suo catalogo di bandi (decisione del 22/12/2026).
 *
 * Aggiunge lo studio, il codice e l'edizione, e l'avviso del radar da cui il
 * bando è nato. Non elimina e non duplica niente: ogni bando esistente va allo
 * studio che lo usa.
 *
 * Se un bando fosse già usato da DUE studi non c'è una risposta giusta da dare
 * qui: la migrazione si ferma prima di toccare qualsiasi cosa e dice quali
 * sono, invece di toglierlo a uno dei due in silenzio.
 */
return new class extends Migration
{
    /** Le tabelle con uno studio che indicano un bando. */
    private const USES = [
        'grant_applications' => 'grant_program_id',
        'grant_opportunities' => 'grant_program_id',
        'mandates' => 'grant_program_id',
        'work_item_templates' => 'grant_program_id',
        'projects' => 'grant_reference_id',
    ];

    public function up(): void
    {
        $owners = $this->owners();

        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->string('tenant_id', 64)->default('default')->after('id')->index();
            $table->string('code', 100)->nullable()->after('slug');
            $table->string('edition', 100)->nullable()->after('code');
            $table->foreignId('radar_item_id')->nullable()->after('edition')
                ->constrained('radar_items')->nullOnDelete();
        });

        foreach ($owners as $programId => $tenantId) {
            DB::table('grant_programs')->where('id', $programId)->update(['tenant_id' => $tenantId]);
        }

        foreach (DB::table('radar_items')->whereNotNull('grant_program_id')->get(['id', 'grant_program_id']) as $item) {
            DB::table('grant_programs')->where('id', $item->grant_program_id)->update(['radar_item_id' => $item->id]);
        }
    }

    public function down(): void
    {
        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('radar_item_id');
        });

        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id']);
        });

        Schema::table('grant_programs', function (Blueprint $table): void {
            $table->dropColumn(['tenant_id', 'code', 'edition']);
        });
    }

    /**
     * @return array<int, string> bando => studio
     */
    private function owners(): array
    {
        $used = [];

        foreach (self::USES as $table => $column) {
            $rows = DB::table($table)->whereNotNull($column)
                ->distinct()->get([$column.' as program_id', 'tenant_id']);

            foreach ($rows as $row) {
                $used[(int) $row->program_id][(string) ($row->tenant_id ?? 'default')] = true;
            }
        }

        $shared = array_filter($used, fn (array $tenants): bool => count($tenants) > 1);

        if ($shared !== []) {
            throw new RuntimeException(
                'Bandi usati da più studi: '.implode('; ', array_map(
                    fn (int $id, array $tenants): string => '#'.$id.' ('.implode(', ', array_keys($tenants)).')',
                    array_keys($shared),
                    $shared
                )).'. Va deciso a chi restano prima di separare i cataloghi. Nessuna modifica fatta.'
            );
        }

        $authors = DB::table('grant_programs')
            ->join('users', 'users.id', '=', 'grant_programs.created_by')
            ->pluck('users.tenant_id', 'grant_programs.id');

        $owners = [];

        foreach (DB::table('grant_programs')->pluck('id') as $id) {
            $owners[(int) $id] = isset($used[(int) $id])
                ? (string) array_key_first($used[(int) $id])
                : (string) ($authors[$id] ?? 'default');
        }

        return $owners;
    }
};
