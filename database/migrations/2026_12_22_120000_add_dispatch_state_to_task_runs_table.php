<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 让 task_runs 成为排队的唯一事实来源：Redis 只承载已获准入的少量消息。
 *
 * 四列均允许为空。lane 为空表示升级前写入、已由旧代码直接投递的记录，继续走原有恢复逻辑，
 * 因此迁移不改写历史数据，新旧版本短暂并存时也不会互相丢单。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_runs', function (Blueprint $table): void {
            $table->string('lane', 16)->nullable();
            $table->timestamp('available_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->string('wait_reason', 32)->nullable();
            $table->index(['status', 'lane', 'dispatched_at', 'available_at'], 'task_runs_dispatch_index');
            $table->index(['lane', 'model_access_admin_id', 'started_at'], 'task_runs_fairness_index');
        });
    }

    public function down(): void
    {
        Schema::table('task_runs', function (Blueprint $table): void {
            $table->dropIndex('task_runs_dispatch_index');
            $table->dropIndex('task_runs_fairness_index');
        });
        Schema::table('task_runs', function (Blueprint $table): void {
            $table->dropColumn(['lane', 'available_at', 'dispatched_at', 'wait_reason']);
        });
    }
};
