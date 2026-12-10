<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_site_report_activities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id');
            $table->foreignId('daily_site_report_id');
            $table->foreignId('phase_id')->nullable();
            $table->foreignId('task_id')->nullable();
            $table->text('description');
            $table->decimal('quantity', 12, 3)->nullable();
            $table->string('unit', 50)->nullable();
            $table->decimal('progress_percentage', 5, 2)->nullable();
            $table->string('phase_name_snapshot', 200)->nullable();
            $table->string('task_title_snapshot', 255)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'daily_site_report_id', 'id'], 'dsr_activities_company_report_order_index');
            $table->index('daily_site_report_id', 'dsr_activities_report_index');
            $table->index('phase_id', 'dsr_activities_phase_index');
            $table->index('task_id', 'dsr_activities_task_index');

            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
            $table->foreign('daily_site_report_id', 'dsr_activities_report_fk')->references('id')->on('daily_site_reports')->cascadeOnDelete();
            $table->foreign('phase_id')->references('id')->on('project_phases')->nullOnDelete();
            $table->foreign('task_id')->references('id')->on('tasks')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_site_report_activities');
    }
};
