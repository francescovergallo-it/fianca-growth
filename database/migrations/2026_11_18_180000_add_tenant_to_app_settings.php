<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Impostazioni per studio.
 *
 * Ogni riga appartiene a uno studio, oppure alla **piattaforma** — il valore
 * di riserva per tutti gli studi. La piattaforma si identifica con `'*'` e non
 * con NULL, e la ragione è MariaDB: un indice unico accetta più NULL, quindi
 * con `(NULL, 'mail.host')` si potrebbero creare due righe uguali e la seconda
 * vincerebbe o perderebbe a caso. Con `'*'` il vincolo funziona davvero.
 *
 * `key` scende da 255 a 120 caratteri: l'indice unico composto (64 + 255) ×4
 * byte sfiorerebbe il limite di InnoDB. Le chiavi reali sono tipo
 * `mail.host` e `studio.vat_number`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('app_settings', 'tenant_id')) {
            return;
        }

        Schema::table('app_settings', function (Blueprint $table): void {
            $table->dropUnique('app_settings_key_unique');
        });

        Schema::table('app_settings', function (Blueprint $table): void {
            $table->string('key', 120)->change();
            $table->string('tenant_id', 64)->default('*')->after('id');
        });

        // Le righe esistenti sono della piattaforma: erano uniche e globali.
        DB::table('app_settings')->whereNull('tenant_id')->update(['tenant_id' => '*']);

        Schema::table('app_settings', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'key'], 'app_settings_tenant_key_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('app_settings', 'tenant_id')) {
            return;
        }

        /*
         * Tornando indietro, `key` ridiventa unica: le impostazioni di studio
         * andrebbero in conflitto con quelle di piattaforma. Si eliminano le
         * righe di studio, che sono personalizzazioni ricostruibili dal
         * pannello — perdere la riserva di piattaforma sarebbe peggio.
         */
        DB::table('app_settings')->where('tenant_id', '!=', '*')->delete();

        Schema::table('app_settings', function (Blueprint $table): void {
            $table->dropUnique('app_settings_tenant_key_unique');
        });

        Schema::table('app_settings', function (Blueprint $table): void {
            $table->dropColumn('tenant_id');
        });

        Schema::table('app_settings', function (Blueprint $table): void {
            $table->string('key', 255)->change();
            $table->unique('key', 'app_settings_key_unique');
        });
    }
};
