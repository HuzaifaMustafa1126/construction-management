<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite requires the table checks and composite references at creation.
        $id = DB::getDriverName() === 'sqlite'
            ? 'INTEGER PRIMARY KEY AUTOINCREMENT'
            : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';

        $engine = DB::getDriverName() === 'sqlite' ? '' : ' ENGINE=InnoDB';

        DB::statement(<<<SQL
            CREATE TABLE project_workers (
                id {$id},
                company_id BIGINT UNSIGNED NOT NULL,
                project_id BIGINT UNSIGNED NOT NULL,
                worker_id BIGINT UNSIGNED NOT NULL,
                start_date DATE NOT NULL,
                end_date DATE NULL,
                daily_rate DECIMAL(12,2) NOT NULL CHECK (daily_rate >= 0),
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                CHECK (end_date IS NULL OR end_date >= start_date),
                UNIQUE (company_id, project_id, worker_id, id),
                FOREIGN KEY (company_id, project_id) REFERENCES projects(company_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (company_id, worker_id) REFERENCES workers(company_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE RESTRICT
            ){$engine}
            SQL);

        Schema::table('project_workers', function (Blueprint $table): void {
            $table->index(['company_id', 'project_id', 'start_date', 'end_date'], 's6_2_co_project_start_date_end_date');
            $table->index(['company_id', 'worker_id', 'project_id', 'start_date', 'end_date'], 's6_2_co_worker_project_start_date_end_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_workers');
    }
};
