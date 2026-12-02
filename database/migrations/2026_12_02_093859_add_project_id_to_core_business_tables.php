<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tasks')) {
            Schema::table('tasks', function (Blueprint $table): void {
                if (! Schema::hasColumn('tasks', 'project_id')) {
                    $table->unsignedBigInteger('project_id')->nullable();
                    $table->index(['project_id', 'status'], 'tasks_project_status_idx');
                }
            });
        }

        if (Schema::hasTable('articles')) {
            Schema::table('articles', function (Blueprint $table): void {
                if (! Schema::hasColumn('articles', 'project_id')) {
                    $table->unsignedBigInteger('project_id')->nullable();
                    $table->index(['project_id', 'status', 'published_at'], 'articles_project_status_published_idx');
                }
            });
        }

        foreach (['ai_visibility_runs', 'ai_visibility_topics', 'ai_visibility_competitors'] as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                if (! Schema::hasColumn($tableName, 'project_id')) {
                    $table->unsignedBigInteger('project_id')->nullable();
                    $table->index(['project_id'], $tableName.'_project_id_idx');
                }
            });
        }

        if (DB::getDriverName() !== 'sqlite') {
            if (Schema::hasTable('view_logs') && Schema::hasColumn('view_logs', 'hosted_site_profile_id') && ! Schema::hasIndex('view_logs', 'view_logs_hosted_created_idx')) {
                Schema::table('view_logs', function (Blueprint $table): void {
                    $table->index(['hosted_site_profile_id', 'created_at'], 'view_logs_hosted_created_idx');
                });
            }

            if (Schema::hasTable('lead_submissions') && Schema::hasColumn('lead_submissions', 'hosted_site_profile_id') && ! Schema::hasIndex('lead_submissions', 'lead_submissions_hosted_created_idx')) {
                Schema::table('lead_submissions', function (Blueprint $table): void {
                    $table->index(['hosted_site_profile_id', 'created_at'], 'lead_submissions_hosted_created_idx');
                });
            }
        }

        $this->backfillDefaultProjectOwnership();
    }

    public function down(): void
    {
        if (Schema::hasTable('lead_submissions') && Schema::hasIndex('lead_submissions', 'lead_submissions_hosted_created_idx')) {
            Schema::table('lead_submissions', function (Blueprint $table): void {
                $table->dropIndex('lead_submissions_hosted_created_idx');
            });
        }

        if (Schema::hasTable('view_logs') && Schema::hasIndex('view_logs', 'view_logs_hosted_created_idx')) {
            Schema::table('view_logs', function (Blueprint $table): void {
                $table->dropIndex('view_logs_hosted_created_idx');
            });
        }

        $tableIndexes = [
            'ai_visibility_competitors' => 'ai_visibility_competitors_project_id_idx',
            'ai_visibility_topics' => 'ai_visibility_topics_project_id_idx',
            'ai_visibility_runs' => 'ai_visibility_runs_project_id_idx',
            'articles' => 'articles_project_status_published_idx',
            'tasks' => 'tasks_project_status_idx',
        ];

        foreach ($tableIndexes as $tableName => $indexName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            if (Schema::hasIndex($tableName, $indexName)) {
                Schema::table($tableName, function (Blueprint $table) use ($indexName): void {
                    $table->dropIndex($indexName);
                });
            }
            if (Schema::hasColumn($tableName, 'project_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropColumn('project_id');
                });
            }
        }
    }

    private function backfillDefaultProjectOwnership(): void
    {
        if (! Schema::hasTable('projects')) {
            return;
        }

        $defaultProjectId = DB::table('projects')->where('is_default', true)->value('id');
        if ($defaultProjectId === null) {
            return;
        }

        // Only backfill non-distribution-only and primary-site tasks to the default project;
        // hosted-site/channel-only tasks (including hosted-site topic tasks) remain NULL.
        if (Schema::hasTable('tasks') && Schema::hasColumn('tasks', 'project_id')) {
            $hasTargetSiteKey = Schema::hasColumn('tasks', 'target_site_key');
            $hasContentType = Schema::hasColumn('tasks', 'content_type');
            $taskBackfill = DB::table('tasks')
                ->whereNull('project_id')
                ->where(function ($query): void {
                    $query->whereNull('publish_scope')
                        ->orWhere('publish_scope', '!=', 'distribution_only');
                });
            if ($hasTargetSiteKey && $hasContentType) {
                $taskBackfill->where(function ($query): void {
                    $query->whereNull('content_type')
                        ->orWhere('content_type', '!=', 'topic')
                        ->orWhereNull('target_site_key')
                        ->orWhere('target_site_key', 'primary');
                });
            }
            $taskBackfill->update(['project_id' => $defaultProjectId]);
        }

        if (Schema::hasTable('articles') && Schema::hasColumn('articles', 'project_id')) {
            DB::table('articles')
                ->whereNull('project_id')
                ->where(function ($query): void {
                    $query->whereNull('task_id')
                        ->orWhereExists(function ($taskQuery): void {
                            $taskQuery->selectRaw('1')
                                ->from('tasks')
                                ->whereColumn('tasks.id', 'articles.task_id')
                                ->where(function ($scope): void {
                                    $scope->whereNull('tasks.publish_scope')
                                        ->orWhere('tasks.publish_scope', '!=', 'distribution_only');
                                });
                        });
                })
                ->update(['project_id' => $defaultProjectId]);
        }

        foreach (['ai_visibility_runs', 'ai_visibility_topics', 'ai_visibility_competitors'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'project_id')) {
                DB::table($tableName)
                    ->whereNull('project_id')
                    ->update(['project_id' => $defaultProjectId]);
            }
        }
    }
};
