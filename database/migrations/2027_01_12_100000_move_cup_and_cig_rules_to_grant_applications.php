<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dove vanno riportati CUP e CIG si decide sulla pratica, non sul bando.
 *
 * Le pratiche già aperte ricevono la risposta che aveva il loro bando, così i
 * controlli restano uguali. Le colonne del bando restano dove sono: non si
 * leggono più, ma non si cancella niente.
 */
return new class extends Migration
{
    private const RULES = ['requires_cup_in_invoice', 'requires_cup_in_payment_reason', 'requires_cig'];

    public function up(): void
    {
        Schema::table('grant_applications', function (Blueprint $table): void {
            $table->boolean('requires_cup_in_invoice')->nullable()->after('cig');
            $table->boolean('requires_cup_in_payment_reason')->nullable()->after('requires_cup_in_invoice');
            $table->boolean('requires_cig')->nullable()->after('requires_cup_in_payment_reason');
        });

        $programs = DB::table('grant_programs')
            ->where(function ($query): void {
                foreach (self::RULES as $rule) {
                    $query->orWhereNotNull($rule);
                }
            })
            ->get(['id', ...self::RULES]);

        foreach ($programs as $program) {
            DB::table('grant_applications')
                ->where('grant_program_id', $program->id)
                ->update(array_intersect_key((array) $program, array_flip(self::RULES)));
        }
    }

    public function down(): void
    {
        Schema::table('grant_applications', function (Blueprint $table): void {
            $table->dropColumn(self::RULES);
        });
    }
};
