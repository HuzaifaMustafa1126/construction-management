<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_photo_derivatives', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_photo_id')->constrained()->restrictOnDelete();
            $table->enum('variant', ['thumbnail', 'preview']);
            $table->enum('status', ['pending', 'ready', 'failed'])->default('pending');

            // The processor must validate private file metadata before marking a row ready.
            $table->string('disk', 40)->nullable();
            $table->string('path')->nullable();
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('processing_version')->default(1);
            $table->string('failure_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['site_photo_id', 'variant']);
            $table->unique(['disk', 'path']);
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_photo_derivatives');
    }
};
