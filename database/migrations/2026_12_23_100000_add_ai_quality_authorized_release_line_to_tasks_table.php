<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 记录超级管理员认可的人工放行线。
 *
 * 为空表示放行线从未调整过，按质检结果自身的放行线比较，因此不需要改写历史数据。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->unsignedTinyInteger('ai_quality_authorized_release_line')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropColumn('ai_quality_authorized_release_line');
        });
    }
};
