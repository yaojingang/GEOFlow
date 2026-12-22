<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** city_subsite_sync 有 17 个字符，超出原来的 16，PostgreSQL 会拒绝保存；SQLite 不检查长度，无需处理。 */
return new class extends Migration
{
    private const TABLES = ['tasks', 'task_runs'];

    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->string('content_type', 32)->default('article')->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        foreach (self::TABLES as $table) {
            // 已有同步任务时保留较宽的列：截断类型值会让任务无法识别。
            if (DB::table($table)->whereRaw('CHAR_LENGTH(content_type) > 16')->exists()) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->string('content_type', 16)->default('article')->change();
            });
        }
    }
};
