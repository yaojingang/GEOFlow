<?php

namespace Tests\Support;

use App\Data\Ai\AiExecutionContext;
use App\Models\Admin;
use App\Models\AiModel;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\Task;
use App\Models\TaskRun;
use App\Models\Title;
use App\Models\TitleLibrary;
use App\Support\GeoFlow\ApiKeyCrypto;

trait BuildsTaskExecutions
{
    protected function executionAdmin(string $username): Admin
    {
        return Admin::query()->create([
            'username' => $username,
            'password' => 'safe-password',
            'role' => 'admin',
            'status' => 'active',
        ])->refresh();
    }

    /** @param array<string,mixed> $attributes */
    protected function chatModel(Admin $owner, string $modelId, array $attributes = []): AiModel
    {
        $model = new AiModel([
            'name' => $modelId,
            'version' => 'test',
            'api_key' => app(ApiKeyCrypto::class)->encrypt('test-api-key'),
            'model_id' => $modelId,
            'model_type' => 'chat',
            'api_url' => 'https://ai.example.test',
            'status' => 'active',
        ]);
        $model->forceFill(array_merge([
            'owner_admin_id' => $owner->id,
            'access_scope' => AiModel::ACCESS_SCOPE_USER_CONTENT,
        ], $attributes))->save();

        return $model;
    }

    protected function titleLibrary(string $name, int $titles = 3): TitleLibrary
    {
        Category::query()->firstOrCreate(['slug' => 'task-execution'], ['name' => 'Task execution']);
        $library = TitleLibrary::query()->create(['name' => $name]);
        for ($i = 1; $i <= $titles; $i++) {
            Title::query()->create(['library_id' => $library->id, 'title' => $name.' title '.$i, 'keyword' => 'geo']);
        }

        return $library;
    }

    /** @param array<string,mixed> $attributes */
    protected function articleTask(Admin $admin, AiModel $model, string $name, array $attributes = []): Task
    {
        $task = Task::query()->create([
            'name' => $name,
            'ai_model_id' => $model->id,
            'title_library_id' => $attributes['title_library_id'] ?? $this->titleLibrary($name)->id,
            'status' => 'active',
            'schedule_enabled' => 1,
            'max_retry_count' => 3,
        ]);
        $task->forceFill(array_merge([
            'model_access_admin_id' => $admin->id,
            'model_access_admin_role' => 'admin',
            'model_access_policy_version' => AiExecutionContext::CURRENT_RESOLVER_POLICY_VERSION,
            'draft_limit' => 10,
            'article_limit' => 10,
            'created_count' => 0,
            'loop_count' => 0,
            'need_review' => 1,
            'publish_scope' => 'local_only',
            'next_run_at' => now()->subMinute(),
            'next_publish_at' => now()->addDay(),
        ], $attributes))->save();

        return $task->refresh();
    }

    protected function dueDraft(Task $task, string $slug): Article
    {
        return Article::query()->create([
            'title' => $slug,
            'slug' => $slug,
            'content' => 'Approved draft content.',
            'category_id' => Category::query()->firstOrFail()->id,
            'author_id' => Author::query()->firstOrCreate(['name' => 'Task execution author'])->id,
            'task_id' => $task->id,
            'status' => 'draft',
            'review_status' => 'approved',
            'publication_intent' => 'scheduled',
        ]);
    }

    protected function taskRun(?int $runId): TaskRun
    {
        return TaskRun::query()->findOrFail((int) $runId);
    }

    /** @return array<string,mixed> */
    protected function chatCompletion(string $content = "# Article\n\nGenerated body."): array
    {
        return [
            'model' => 'test',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 4, 'completion_tokens' => 6, 'total_tokens' => 10],
        ];
    }
}
