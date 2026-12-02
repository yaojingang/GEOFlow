<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('admins')) {
            return;
        }

        Schema::table('admins', function (Blueprint $table): void {
            if (! Schema::hasColumn('admins', 'project_scope_mode')) {
                $table->string('project_scope_mode', 16)
                    ->default('all')
                    ->after('role')
                    ->comment('all 或 assigned；super_admin 固定 all，staff/client 固定 assigned');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('admins') || ! Schema::hasColumn('admins', 'project_scope_mode')) {
            return;
        }

        Schema::table('admins', function (Blueprint $table): void {
            $table->dropColumn('project_scope_mode');
        });
    }
};
