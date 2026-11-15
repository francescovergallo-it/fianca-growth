<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compliance_status', function (Blueprint $table): void {
            $table->string('coverage_type', 30)->default('integration_needed')->after('status');
            $table->string('evidence_status', 20)->default('missing')->after('coverage_type');
            $table->string('owner')->nullable()->after('phase_detected');
            $table->date('due_date')->nullable()->after('owner');
            $table->text('document_links')->nullable()->after('evidence');
        });
    }

    public function down(): void
    {
        Schema::table('compliance_status', function (Blueprint $table): void {
            $table->dropColumn([
                'coverage_type',
                'evidence_status',
                'owner',
                'due_date',
                'document_links',
            ]);
        });
    }
};

