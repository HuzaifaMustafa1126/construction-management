<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_document_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('document_type', 64);
            $table->string('template_id', 64);
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->json('overrides')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->timestamps();
            $table->unique(['company_id', 'document_type'], 'company_document_settings_type_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_document_settings');
    }
};
