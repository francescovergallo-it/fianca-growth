<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('grant_references', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('funding_entity')->nullable();
            $table->text('description')->nullable();
            $table->string('google_drive_folder_id')->nullable();
            $table->string('awarded_practice_drive_file_id')->nullable();
            $table->string('closed_practice_drive_file_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('grant_references');
    }
};
