<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['projects', 'users'] as $parent) {
            Schema::table($parent, function (Blueprint $table) use ($parent): void {
                $table->unique(['company_id', 'id'], $parent.'_tenant_identity');
            });
        }
    }

    public function down(): void
    {
        foreach (['users', 'projects'] as $parent) {
            Schema::table($parent, function (Blueprint $table) use ($parent): void {
                $table->dropUnique($parent.'_tenant_identity');
            });
        }
    }
};
