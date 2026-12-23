<?php

namespace App\Console\Commands;

use App\Models\Article;
use App\Models\Task;
use App\Models\TaskRun;
use App\Services\CitySubsites\CitySubsiteSyncTaskService;
use App\Services\GeoFlow\JobQueueService;
use App\Services\GeoFlow\TaskRunDispatcher;
use App\Services\Topics\TopicTaskService;
use App\Support\GeoFlow\AiExecutionErrorSanitizer;
use App\Support\GeoFlow\TaskQueueLane;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * GeoFlow 任务调度命令（对齐 bak/bin/cron.php 的入队判定）。
 *
 * 目标：
 * 1. 按任务状态与时间窗口筛选“应执行任务”；
 * 2. 文章任务的到期发布与草稿生成各最多一条待执行记录，生成再慢也不影响按时发布；
 * 3. 入队成功后推进 next_run_at，形成周期调度；
 * 4. 全部任务处理完后统一分配并发名额，积压留在数据库，不会成批写入 Redis。
 */
class GeoFlowScheduleTasksCommand extends Command
{
    protected $signature = 'geoflow:schedule-tasks';

    protected $description = 'Scan active GeoFlow tasks and enqueue due jobs';

    /** cron 触发时刻有 1-2 秒抖动，允许提前几秒视为到期，避免整轮推迟一分钟。 */
    private const DUE_TOLERANCE_SECONDS = 5;

    /** 任务本身无法入队（权限失效、站点被删除等）时，再次尝试前的等待时间。 */
    private const SCHEDULING_FAILURE_SECONDS = 300;

    /** 草稿被审核、风险或质检拦截且没有任何变化时，两次发布尝试的最长间隔。 */
    private const BLOCKED_PUBLISH_MAX_SECONDS = 300;

    public function __construct(
        private readonly JobQueueService $jobQueueService,
        private readonly TaskRunDispatcher $taskRunDispatcher,
    ) {
        parent::__construct();
    }

    /**
     * 扫描活跃任务并按条件入队。
     */
    public function handle(): int
    {
        $now = now();
        $queuedCount = 0;
        $skippedCount = 0;
        $recoveredCount = $this->jobQueueService->batch(function () use ($now, &$queuedCount, &$skippedCount): int {
            $recoveredCount = $this->jobQueueService->recoverStaleJobs();
            $this->jobQueueService->adoptChangedModels();
            $this->scheduleActiveTasks($now, $queuedCount, $skippedCount);

            return $recoveredCount;
        });
        $this->taskRunDispatcher->annotateWaiting();
        $this->taskRunDispatcher->reclaimAbandonedGenerationMessages();

        $this->info(sprintf(
            'GeoFlow scheduler done: queued=%d, skipped=%d, recovered=%d',
            $queuedCount,
            $skippedCount,
            $recoveredCount
        ));

        return self::SUCCESS;
    }

    private function scheduleActiveTasks(Carbon $now, int &$queuedCount, int &$skippedCount): void
    {
        Task::query()
            ->select(['id', 'name', 'status', 'is_loop', 'published_count', 'publish_scope', 'publish_interval', 'draft_limit', 'article_limit', 'content_type', 'target_site_key', 'topic_config_version', 'topic_limit', 'topic_settings', 'title_library_id', 'created_count', 'next_run_at', 'next_publish_at', 'schedule_enabled', 'last_error_at'])
            ->where('status', 'active')
            ->orderBy('id')
            ->chunkById(200, function (Collection $tasks) use ($now, &$queuedCount, &$skippedCount): void {
                $this->scheduleTaskBatch($tasks, $now, $queuedCount, $skippedCount);
            });
    }

    /**
     * @param  Collection<int, Task>  $tasks
     */
    private function scheduleTaskBatch(
        Collection $tasks,
        Carbon $now,
        int &$queuedCount,
        int &$skippedCount,
    ): void {
        $taskIds = $tasks->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        /** @var array<int,array<string,true>> $activeLanes 键为任务 ID，升级前写入的记录没有通道，视为占用全部通道 */
        $activeLanes = [];
        TaskRun::query()
            ->whereIn('task_id', $taskIds)
            ->whereIn('status', ['pending', 'running'])
            ->distinct()
            ->get(['task_id', 'lane'])
            ->each(static function (TaskRun $run) use (&$activeLanes): void {
                foreach ($run->lane === null ? [TaskQueueLane::CONTROL, TaskQueueLane::GENERATION] : [$run->lane] as $lane) {
                    $activeLanes[(int) $run->task_id][$lane] = true;
                }
            });
        $articleStats = DB::table('articles')
            ->selectRaw("
                task_id,
                SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) AS draft_articles,
                SUM(CASE WHEN ".Article::scheduledCandidateSql().' THEN 1 ELSE 0 END) AS publishable_drafts,
                MAX(CASE WHEN '.Article::scheduledCandidateSql().' THEN articles.updated_at END) AS drafts_changed_at
            ')
            ->whereIn('task_id', $taskIds)
            ->whereNull('deleted_at')
            ->groupBy('task_id')
            ->get()
            ->mapWithKeys(static fn (object $row): array => [
                (int) $row->task_id => [
                    'draft_articles' => (int) ($row->draft_articles ?? 0),
                    'publishable_drafts' => (int) ($row->publishable_drafts ?? 0),
                    'drafts_changed_at' => (string) ($row->drafts_changed_at ?? ''),
                ],
            ]);
        $qualityChangedAt = $this->qualityChangedAt($articleStats);

        foreach ($tasks as $task) {
            $taskId = (int) $task->id;
            try {
                $queued = $this->scheduleTask(
                    $task,
                    $now,
                    $activeLanes[$taskId] ?? [],
                    $articleStats->get($taskId, ['draft_articles' => 0, 'publishable_drafts' => 0, 'drafts_changed_at' => '']),
                    $qualityChangedAt[$taskId] ?? '',
                );
            } catch (Throwable $exception) {
                $queued = false;
                $this->recordSchedulingFailure($taskId, $now, $exception);
            }

            $queued ? $queuedCount++ : $skippedCount++;
        }
    }

    /**
     * @param  array<string,true>  $activeLanes
     * @param  array{draft_articles:int,publishable_drafts:int,drafts_changed_at:string}  $stats
     * @return bool 本轮是否有执行入队
     */
    private function scheduleTask(Task $task, Carbon $now, array $activeLanes, array $stats, string $qualityChangedAt): bool
    {
        $taskId = (int) $task->id;
        $dueAt = $now->copy()->addSeconds(self::DUE_TOLERANCE_SECONDS);
        if ((int) ($task->schedule_enabled ?? 1) !== 1) {
            return false;
        }

        if ($task->content_type === CitySubsiteSyncTaskService::CONTENT_TYPE) {
            if ($activeLanes === []
                && ($task->next_run_at === null || $task->next_run_at->lte($dueAt))
                && app(CitySubsiteSyncTaskService::class)->hasWork($task)) {
                $id = $this->jobQueueService->enqueueTaskJob($taskId, 'city_subsite_sync');
                if ($id !== null) {
                    Task::query()->whereKey($taskId)->update(['next_run_at' => $now->copy()->addSeconds(max(60, (int) ($task->publish_interval ?: 3600)))]);

                    return true;
                }
            }

            return false;
        }

        if ($task->content_type === 'topic') {
            // 专题任务同一时刻只有一条执行。等待名额的生成让位给已到期的发布，之后由下一次调度重新排队。
            if (isset($activeLanes[TaskQueueLane::GENERATION]) && ! isset($activeLanes[TaskQueueLane::CONTROL])) {
                return $this->jobQueueService->publishInsteadOfWaitingTopicGeneration($task);
            }

            $isScheduled = $task->next_run_at === null || $task->next_run_at->lte($dueAt);
            if ($activeLanes === []
                && ($isScheduled ? app(TopicTaskService::class)->hasWork($task) : $this->topicPublishIsHeldByFailure($task, $now))) {
                $id = $this->jobQueueService->enqueueTaskJob($taskId, 'generate_topic');
                if ($id !== null) {
                    if ($isScheduled) {
                        Task::query()->whereKey($taskId)->update(['next_run_at' => $now->copy()->addMinute()]);
                    }

                    return true;
                }
            }

            return false;
        }
        $articleLimit = max(1, (int) ($task->article_limit ?? $task->draft_limit ?? 10));
        $draftLimit = max(1, (int) ($task->draft_limit ?? 10));
        $createdCount = (int) ($task->created_count ?? 0);
        $draftCount = (int) ($stats['draft_articles'] ?? 0);
        $publishableDrafts = (int) ($stats['publishable_drafts'] ?? 0);
        $nextPublishAt = $task->next_publish_at instanceof Carbon ? $task->next_publish_at : null;
        $canGenerate = $createdCount < $articleLimit && $draftCount < $draftLimit;
        $canPublishNow = ! $task->isDraftOnly() && $publishableDrafts > 0 && ($nextPublishAt === null || ! $nextPublishAt->greaterThan($now));

        if (! $canGenerate && ! $canPublishNow) {
            if ($publishableDrafts > 0 && $nextPublishAt instanceof Carbon && ! $task->next_run_at?->equalTo($nextPublishAt)) {
                Task::query()->whereKey($taskId)->update([
                    'next_run_at' => $nextPublishAt,
                    'updated_at' => now(),
                ]);
            }

            return false;
        }

        // 首次无 next_run_at 时仅初始化，不在当前轮直接入队（与 bak 保持一致）。
        if (! $task->next_run_at instanceof Carbon) {
            $this->jobQueueService->initializeTaskSchedule($taskId);

            return false;
        }

        $queued = false;
        if ($canPublishNow
            && ! isset($activeLanes[TaskQueueLane::CONTROL])
            && $this->shouldAttemptPublish($taskId, $now, implode('|', [
                $publishableDrafts,
                $stats['drafts_changed_at'],
                $qualityChangedAt,
                $nextPublishAt?->getTimestamp(),
            ]))) {
            $queued = $this->jobQueueService->enqueueTaskJob($taskId, JobQueueService::JOB_TYPE_PUBLISH) !== null;
        }

        if ($canGenerate
            && $task->next_run_at->lte($dueAt)
            && ! isset($activeLanes[TaskQueueLane::GENERATION])
            && $this->jobQueueService->enqueueTaskJob($taskId, 'generate_article', ['source' => 'scheduled_generation']) !== null) {
            // 生成与发布解耦：调度器保持分钟级扫描，发布节奏由 next_publish_at 控制。
            Task::query()->whereKey($taskId)->update([
                'next_run_at' => $now->copy()->addSeconds(60),
                'updated_at' => now(),
            ]);
            $queued = true;
        }

        return $queued;
    }

    /**
     * 单个任务出错（如执行账号的权限已失效）只跳过它自己，不能中断其余任务的调度。
     */
    private function recordSchedulingFailure(int $taskId, Carbon $now, Throwable $exception): void
    {
        $message = app(AiExecutionErrorSanitizer::class)->sanitize($exception, 'Task scheduling failed');
        report(new RuntimeException('Task scheduling failed for task '.$taskId.': '.$message));
        Task::query()->whereKey($taskId)->update([
            'last_error_at' => $now,
            'last_error_message' => $message,
            'next_run_at' => $now->copy()->addSeconds(self::SCHEDULING_FAILURE_SECONDS),
        ]);
    }

    /**
     * 专题任务的生成与发布共用 next_run_at。生成失败产生的冷却不能推迟已到期的专题发布，
     * 此时只放行发布，冷却时间保持不变。
     */
    private function topicPublishIsHeldByFailure(Task $task, Carbon $now): bool
    {
        if ($task->last_error_at === null) {
            return false;
        }
        $dueRun = app(TopicTaskService::class)->dueRun($task);

        return $dueRun !== null
            && $this->shouldAttemptPublish((int) $task->id, $now, 'topic|'.$dueRun->id.'|'.$dueRun->updated_at);
    }

    /**
     * 各任务待发布草稿最近一次质检状态变化的时间，用于判断被拦截的草稿是否值得重新尝试。
     *
     * @param  Collection<int, array{draft_articles:int,publishable_drafts:int,drafts_changed_at:string}>  $articleStats
     * @return array<int,string>
     */
    private function qualityChangedAt(Collection $articleStats): array
    {
        $taskIds = $articleStats->filter(static fn (array $stats): bool => $stats['publishable_drafts'] > 0)->keys()->all();
        if ($taskIds === []) {
            return [];
        }

        return DB::table('article_ai_quality_checks')
            ->join('articles', 'articles.id', '=', 'article_ai_quality_checks.article_id')
            ->whereIn('articles.task_id', $taskIds)
            ->where('articles.status', 'draft')
            ->whereNull('articles.deleted_at')
            ->groupBy('articles.task_id')
            ->selectRaw('articles.task_id, MAX(article_ai_quality_checks.updated_at) AS changed_at')
            ->pluck('changed_at', 'task_id')
            ->map(static fn (mixed $value): string => (string) $value)
            ->all();
    }

    /**
     * 上一次尝试后草稿和质检都没有变化，说明仍被拦截，逐步拉长到五分钟一次；一有变化立即重试。
     */
    private function shouldAttemptPublish(int $taskId, Carbon $now, string $fingerprint): bool
    {
        $key = 'geoflow:publish-attempt:'.$taskId;
        $previous = Cache::get($key);
        $attempts = is_array($previous) && ($previous['fingerprint'] ?? null) === $fingerprint
            ? (int) $previous['attempts']
            : 0;
        if ($attempts > 0) {
            $waitSeconds = min(self::BLOCKED_PUBLISH_MAX_SECONDS, 60 * $attempts) - self::DUE_TOLERANCE_SECONDS;
            if ($now->getTimestamp() < (int) $previous['attempted_at'] + $waitSeconds) {
                return false;
            }
        }

        Cache::put($key, [
            'fingerprint' => $fingerprint,
            'attempts' => $attempts + 1,
            'attempted_at' => $now->getTimestamp(),
        ], self::BLOCKED_PUBLISH_MAX_SECONDS * 2);

        return true;
    }
}
