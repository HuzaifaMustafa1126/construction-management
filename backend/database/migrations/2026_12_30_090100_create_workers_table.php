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
            CREATE TABLE workers (
                id {$id},
                company_id BIGINT UNSIGNED NOT NULL,
                name VARCHAR(200) NOT NULL CHECK (length(trim(name)) > 0),
                phone VARCHAR(50) NULL,
                cnic_encrypted TEXT NULL,
                cnic_lookup_digest CHAR(64) NULL,
                trade VARCHAR(100) NOT NULL CHECK (trade IN ('mason','helper','electrician','plumber','carpenter','painter','steel_fixer','operator','welder','supervisor','other')),
                daily_rate DECIMAL(12,2) NULL CHECK (daily_rate >= 0),
                joining_date DATE NULL,
                status VARCHAR(16) NOT NULL CHECK (status IN ('active','inactive')),
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                deleted_at TIMESTAMP NULL,
                CHECK ((cnic_encrypted IS NULL AND cnic_lookup_digest IS NULL) OR
                    (cnic_encrypted IS NOT NULL AND length(trim(cnic_encrypted)) > 0
                     AND cnic_lookup_digest IS NOT NULL AND length(cnic_lookup_digest) = 64)),
                UNIQUE (company_id, id),
                UNIQUE (company_id, cnic_lookup_digest),
                FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE RESTRICT
            ){$engine}
            SQL);

        Schema::table('workers', function (Blueprint $table): void {
            $table->index(['company_id', 'status', 'trade'], 's6_1_co_status_trade');
            $table->index(['company_id', 'name'], 's6_1_co_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workers');
    }
};
