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

        // SQLite JSON affinity can coerce numeric-looking strings. Store JSON as validated text.
        $json = DB::getDriverName() === 'sqlite' ? 'TEXT' : 'JSON';

        DB::statement(<<<SQL
            CREATE TABLE worker_attendance_revisions (
                id {$id},
                company_id BIGINT UNSIGNED NOT NULL,
                worker_attendance_id BIGINT UNSIGNED NOT NULL,
                original_marked_by BIGINT UNSIGNED NOT NULL,
                corrected_by BIGINT UNSIGNED NOT NULL,
                corrected_at DATETIME(6) NOT NULL,
                reason TEXT NOT NULL CHECK (length(trim(reason)) > 0),
                previous_values {$json} NOT NULL CHECK (json_valid(previous_values)),
                updated_values {$json} NOT NULL CHECK (json_valid(updated_values)),
                version INT UNSIGNED NOT NULL CHECK (version > 0),
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                UNIQUE (worker_attendance_id, version),
                FOREIGN KEY (company_id, worker_attendance_id, original_marked_by)
                    REFERENCES worker_attendance(company_id, id, marked_by) ON DELETE RESTRICT,
                FOREIGN KEY (company_id, original_marked_by) REFERENCES users(company_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (company_id, corrected_by) REFERENCES users(company_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE RESTRICT
            ){$engine}
            SQL);

        Schema::table('worker_attendance_revisions', function (Blueprint $table): void {
            $table->index(['company_id', 'worker_attendance_id', 'corrected_at'], 's6_4_co_worker_attendance_corrected_at');
            $table->index(['company_id', 'original_marked_by'], 's6_4_co_original_marked_by');
            $table->index(['company_id', 'corrected_by'], 's6_4_co_corrected_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('worker_attendance_revisions');
    }
};
