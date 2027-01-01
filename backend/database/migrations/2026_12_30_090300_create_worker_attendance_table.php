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
            CREATE TABLE worker_attendance (
                id {$id},
                company_id BIGINT UNSIGNED NOT NULL,
                project_id BIGINT UNSIGNED NOT NULL,
                worker_id BIGINT UNSIGNED NOT NULL,
                project_worker_id BIGINT UNSIGNED NOT NULL,
                attendance_date DATE NOT NULL,
                status VARCHAR(16) NOT NULL CHECK (status IN ('present','absent','half_day','leave')),
                check_in TIME NULL,
                check_out TIME NULL,
                overtime_hours DECIMAL(5,2) NOT NULL DEFAULT 0 CHECK (overtime_hours >= 0),
                remarks VARCHAR(255) NULL,
                marked_by BIGINT UNSIGNED NOT NULL,
                trade_snapshot VARCHAR(100) NOT NULL CHECK (trade_snapshot IN ('mason','helper','electrician','plumber','carpenter','painter','steel_fixer','operator','welder','supervisor','other')),
                daily_rate_snapshot DECIMAL(12,2) NOT NULL CHECK (daily_rate_snapshot >= 0),
                lock_version INT UNSIGNED NOT NULL DEFAULT 1 CHECK (lock_version > 0),
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                CHECK (status IN ('present','half_day') OR (check_in IS NULL AND check_out IS NULL AND overtime_hours = 0)),
                UNIQUE (worker_id, attendance_date),
                UNIQUE (company_id, id),
                UNIQUE (company_id, id, marked_by),
                FOREIGN KEY (company_id, project_id) REFERENCES projects(company_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (company_id, worker_id) REFERENCES workers(company_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (company_id, project_id, worker_id, project_worker_id)
                    REFERENCES project_workers(company_id, project_id, worker_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (company_id, marked_by) REFERENCES users(company_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE RESTRICT
            ){$engine}
            SQL);

        Schema::table('worker_attendance', function (Blueprint $table): void {
            $table->index(['company_id', 'project_id', 'attendance_date', 'worker_id'], 's6_3_co_project_day_worker');
            $table->index(['company_id', 'attendance_date', 'worker_id'], 's6_3_co_day_worker');
            $table->index(['company_id', 'worker_id'], 's6_3_co_worker');
            $table->index(['company_id', 'project_id', 'worker_id', 'project_worker_id'], 's6_attendance_assignment_fk');
            $table->index(['project_worker_id'], 's6_3_project_worker');
            $table->index(['company_id', 'marked_by'], 's6_3_co_marked_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('worker_attendance');
    }
};
