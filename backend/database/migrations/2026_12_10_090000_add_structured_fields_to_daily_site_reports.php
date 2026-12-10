<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_site_reports', function (Blueprint $table): void {
            $table->decimal('temperature', 4, 1)->nullable();
            $table->text('safety_notes')->nullable();
            $table->text('visitor_notes')->nullable();
        });

        Schema::table('daily_site_report_workers', function (Blueprint $table): void {
            $table->decimal('hours', 4, 2)->nullable();
        });
    }

    public function down(): void
    {
        // Dropping these columns discards their values. This is not a data-recovery procedure.
        Schema::table('daily_site_report_workers', function (Blueprint $table): void {
            $table->dropColumn('hours');
        });

        Schema::table('daily_site_reports', function (Blueprint $table): void {
            $table->dropColumn(['temperature', 'safety_notes', 'visitor_notes']);
        });
    }
};
