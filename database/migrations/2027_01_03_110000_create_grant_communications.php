<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Il registro di comunicazioni e PEC di una pratica, visibile solo allo studio. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grant_communications', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default')->index();
            $table->foreignId('grant_application_id')->constrained()->cascadeOnDelete();
            $table->string('direction', 10);
            $table->string('channel', 20);
            $table->date('communicated_at');
            $table->string('counterpart')->nullable();
            $table->string('subject', 500);
            $table->string('protocol_number')->nullable();
            $table->text('notes')->nullable();
            $table->date('reply_due_at')->nullable()->index();
            $table->date('replied_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('grant_communication_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('grant_communication_id')->constrained()->cascadeOnDelete();
            $table->string('disk', 40);
            $table->string('path', 500);
            $table->string('original_filename', 500);
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grant_communication_files');
        Schema::dropIfExists('grant_communications');
    }
};
