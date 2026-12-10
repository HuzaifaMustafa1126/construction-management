<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_site_report_materials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id');
            $table->foreignId('daily_site_report_id');
            $table->foreignId('material_id');
            $table->decimal('quantity', 14, 3);
            $table->string('unit_snapshot', 50);
            $table->string('material_name_snapshot', 255);
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->unique(['daily_site_report_id', 'material_id'], 'dsr_materials_report_material_unique');
            $table->index(['company_id', 'daily_site_report_id', 'id'], 'dsr_materials_company_report_order_index');
            $table->index('material_id', 'dsr_materials_material_index');

            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign('daily_site_report_id', 'dsr_materials_report_fk')->references('id')->on('daily_site_reports')->cascadeOnDelete();
            $table->foreign('material_id')->references('id')->on('materials')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_site_report_materials');
    }
};
