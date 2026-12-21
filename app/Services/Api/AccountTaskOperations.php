<?php

namespace App\Services\Api;

use App\Data\Admin\ProjectScope;
use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\ManagementOperation;
use App\Models\Task;
use App\Models\TaskRun;
use App\Services\Admin\TaskDeliveryEditor;
use App\Services\GeoFlow\DistributionOrchestrator;
use App\Services\GeoFlow\JobQueueService;
use App\Services\GeoFlow\TaskLifecycleService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class AccountTaskOperations
{
    public function __construct(private AccountTaskPolicy $policy, private ManagementInstance $instance, private TaskDeliveryEditor $editor, private TaskLifecycleService $tasks) {}

    public function preview(Request $request, Task $task, string $action, array $data): array
    {
        $actor = $request->attributes->get('account_actor');
        $token = $request->attributes->get('api_auth')->token;
        if ($action === 'tasks.update') {
            $edit = $this->policy->prepare($actor, $task, $token['scopes'][1], $data['changes']);
            $before = $edit['before'];
            $after = $edit['after'];
        } else {
            $before = $this->policy->snapshot($task);
            $this->policy->authorizeWrite($actor, $token['scopes'][1], $task);
            $this->policy->checkChannels($actor, $before['distribution_channel_ids']);
            $this->policy->assertRunnable($task, $actor);
            if (app(JobQueueService::class)->hasPendingOrRunningJob($task->id)) {
                throw new ApiException('job_already_exists', '任务已在排队或执行', 409);
            }
            $after = ['job_type' => $task->content_type === 'topic' ? 'generate_topic' : 'generate_article', 'requires_publication' => $task->requiresPublicationScope()];
        }
        $expiry = now()->addMinutes(5)->timestamp;
        $nonce = (string) Str::uuid();
        $digest = $this->digest($action, $data, $before, $token['id'], $nonce, $expiry);

        return ['allowed' => true, 'action' => $action, 'before' => $before, 'after' => $after, 'plan' => "$nonce.$expiry.$digest", 'expires_at' => $expiry];
    }

    private function digest(string $action, array $data, array $before, int $tokenId, string $nonce, int $expiry): string
    {
        $channels = $data['changes']['distribution_channel_ids'] ?? $before['distribution_channel_ids'];
        $context = [$this->instance->id(), $tokenId, $nonce, $expiry, $action, $data, $before,
            $this->policy->channelRevisions(is_array($channels) ? array_filter($channels, 'is_scalar') : [])];

        return hash_hmac('sha256', json_encode($context, JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function execute(Request $request, int $taskId, string $action, array $data): array
    {
        $id = $request->header('X-Client-Request-Id');
        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{7,127}$/D', $id) || $request->hasHeader('X-Idempotency-Key')) {
            throw new ApiException('invalid_client_request_id', '请单独提供合法的客户端请求 ID', 422);
        }

        return DB::transaction(function () use ($request, $taskId, $id, $action, $data): array {
            [$actor,$token] = app(AccountSession::class)->authenticate($request->bearerToken(), true);
            abort_unless(AccountRollout::permits($actor, 'tasks', true), 403);
            $set = $token['scopes'][1];
            $identity = ['admin_id' => $actor->id, 'instance_id' => $this->instance->id(), 'client_request_id' => $id];
            $hash = hash('sha256', json_encode([$action, $taskId, $data], JSON_THROW_ON_ERROR));
            $existing = ManagementOperation::query()->where($identity)->first();
            if ($existing) {
                if (! hash_equals($existing->request_hash, $hash)) {
                    throw new ApiException('client_request_conflict', '请求 ID 已用于其他操作', 409);
                }

                return $this->receipt($actor, $set, $id) + ['replayed' => true];
            }
            $scope = $this->policy->scope($actor, $data['project_id'], true);
            $task = $this->policy->task($actor, $taskId, $scope);
            $plan = $data['plan'];
            unset($data['plan']);
            [$nonce,$expiry,$digest] = array_pad(explode('.', $plan, 3), 3, '');
            if (! Str::isUuid($nonce) || ! ctype_digit($expiry) || (int) $expiry <= now()->timestamp ||
                ! hash_equals($this->digest($action, $data, $this->policy->snapshot($task), $token['id'], $nonce, (int) $expiry), $digest)
                || ManagementOperation::query()->whereKey($nonce)->exists()) {
                throw new ApiException('stale_plan', '计划失效或目标已变更，请重新预演', 409);
            }
            $channels = $action === 'tasks.update'
                ? $this->policy->prepare($actor, $task, $set, $data['changes'])['channels']
                : $this->policy->snapshot($task)['distribution_channel_ids'];
            try {
                app(DistributionOrchestrator::class)->lockTaskChannelSelection($taskId, $channels);
            } catch (QueryException $e) {
                throw $e;
            } catch (\RuntimeException) {
                throw new ApiException('channel_unavailable', '渠道已变更或正在删除', 409);
            }
            $task = $this->policy->task($actor, $taskId, $this->policy->scope($actor, $data['project_id']), true);
            if ((int) $expiry <= now()->timestamp || ! hash_equals($this->digest($action, $data, $this->policy->snapshot($task), $token['id'], $nonce, (int) $expiry), $digest)) {
                throw new ApiException('stale_plan', '任务版本已改变', 409);
            }
            if ($action === 'tasks.update') {
                $edit = $this->policy->prepare($actor, $task, $set, $data['changes']);
                $this->editor->save($actor, $taskId, $edit['fields'], $edit['channels'], $edit['before']['task_revision'], $edit['city'], $edit['before']['edit_revision']);
                $task->refresh();
                $result = $this->policy->snapshot($task);
                foreach ($edit['after'] as $field => $expected) {
                    if ($result[$field] !== $expected) {
                        throw new ApiException('readback_mismatch', '保存结果不符，已回滚', 409, ['field' => $field]);
                    }
                }
            } else {
                $started = $this->startLocked($actor, $task, $set);
                $result = ['task_id' => $taskId, 'job_id' => $started['started_job_id'], 'status' => 'pending'];
            }
            $operation = ManagementOperation::query()->create($identity + [
                'id' => $nonce, 'operation' => $action, 'request_hash' => $hash,
                'required_scopes' => [AccountSession::MARKER, 'tasks:write', ...($task->requiresPublicationScope() ? ['articles:publish'] : [])],
                'task_id' => $taskId, 'task_run_id' => $result['job_id'] ?? null, 'state' => $action === 'tasks.update' ? 'succeeded' : 'queued',
                'result' => ['project' => $data['project_id'], 'actor_version' => AccountSession::signature($actor), 'permission_set' => $set, 'token_id' => $token['id'], 'channel_revisions' => $this->policy->channelRevisions($channels), 'snapshot' => $this->policy->snapshot($task), 'output' => $result],
            ]);

            return $this->present($operation, $actor, $scope) + ['replayed' => false];
        });
    }

    private function startLocked(Admin $actor, Task $task, string $set): array
    {
        $this->policy->authorizeWrite($actor, $set, $task);
        $this->policy->checkChannels($actor, $this->policy->snapshot($task)['distribution_channel_ids']);
        $this->policy->assertRunnable($task, $actor);
        $started = $this->tasks->startTask($task->id, true, $actor->isSuperAdmin(), $actor, $actor, accountRequest: true);
        if (! isset($started['started_job_id'])) {
            throw new ApiException('job_already_exists', '任务已在排队或执行', 409);
        }

        $task->refresh();

        return $started;
    }

    /** Keep the Web response intact while subjecting the pilot's immediate runs to the same claim guard. */
    public function startFromWeb(Admin $actor, int $taskId): array
    {
        $task = Task::query()->findOrFail($taskId);
        if (! in_array($task->content_type, ['article', 'topic'], true)) {
            return $this->tasks->startTask($taskId, true, $actor->isSuperAdmin(), $actor);
        }

        return DB::transaction(function () use ($actor, $taskId, $task): array {
            $actor = Admin::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless(AccountSession::permitted($actor), 403);
            $scope = $this->policy->scope($actor, $task->project_id, true);
            $ids = $this->policy->snapshot($task)['distribution_channel_ids'];
            app(DistributionOrchestrator::class)->lockTaskChannelSelection($taskId, $ids);
            $locked = $this->policy->task($actor, $taskId, $scope, true);
            if ($this->policy->snapshot($locked)['distribution_channel_ids'] !== $ids) {
                throw new ApiException('channel_changed', '渠道已变更，请刷新后重试', 409);
            }
            $started = $this->startLocked($actor, $locked, 'account');
            $id = (string) Str::uuid();
            $jobId = $started['started_job_id'];
            ManagementOperation::query()->create([
                'id' => $id, 'admin_id' => $actor->id, 'instance_id' => $this->instance->id(), 'client_request_id' => $id,
                'operation' => 'tasks.enqueue', 'request_hash' => hash('sha256', $id),
                'required_scopes' => [AccountSession::MARKER, 'tasks:write', ...($locked->requiresPublicationScope() ? ['articles:publish'] : [])],
                'task_id' => $taskId, 'task_run_id' => $jobId, 'state' => 'queued',
                'result' => ['origin' => 'web', 'project' => $locked->project_id ?? $scope->selectedProjectId(), 'actor_version' => AccountSession::signature($actor),
                    'permission_set' => 'account', 'channel_revisions' => $this->policy->channelRevisions($ids), 'snapshot' => $this->policy->snapshot($locked), 'output' => ['task_id' => $taskId, 'job_id' => $jobId, 'status' => 'pending']],
            ]);

            return $started;
        });
    }

    public function receipt(Admin $actor, string $set, string $id): array
    {
        $operation = ManagementOperation::query()->where('admin_id', $actor->id)->where('instance_id', $this->instance->id())->where('client_request_id', $id)->first();
        if (! $operation || ($operation->required_scopes[0] ?? null) !== AccountSession::MARKER) {
            throw new ApiException('operation_not_found', '没有可见的操作回执', 404);
        }
        if (($operation->required_scopes[1] ?? null) === 'account.actions') {
            return app(AccountManagement::class)->receipt($actor, $set, $operation);
        }
        abort_unless(AccountRollout::permits($actor, 'tasks'), 403);
        $scope = $this->policy->scope($actor, $operation->result['project']);
        $task = $this->policy->task($actor, $operation->task_id, $scope);
        $this->policy->authorizeWrite($actor, $set, $task);
        abort_if(in_array('articles:publish', $operation->required_scopes, true) && $set !== 'account', 403);

        return $this->present($operation, $actor, $scope);
    }

    public function canClaim(TaskRun $run): bool
    {
        $op = ManagementOperation::query()->where('task_run_id', $run->id)->where('task_id', $run->task_id)->where('operation', 'tasks.enqueue')->first();
        if (! $op || ($op->required_scopes[0] ?? null) !== AccountSession::MARKER) {
            return false;
        }
        $actor = Admin::query()->lockForUpdate()->find($op->admin_id);
        if (! $actor || ! AccountSession::permitted($actor) || AccountSession::signature($actor) !== $op->result['actor_version']
            || (($op->result['origin'] ?? 'cli') !== 'web' && ! app(AccountSession::class)->validForClaim($actor, $op->result['token_id'], $op->result['permission_set']))) {
            return false;
        }
        try {
            $scope = $this->policy->scope($actor, $op->result['project'], true);
            $ids = $op->result['snapshot']['distribution_channel_ids'];
            try {
                app(DistributionOrchestrator::class)->lockTaskChannelSelection($run->task_id, $ids);
            } catch (QueryException $e) {
                throw $e;
            } catch (\RuntimeException) {
                return false;
            }
            $task = $this->policy->task($actor, $run->task_id, $scope, true);
            if ($actor->usesAssignedProjectScope() && array_diff($ids, $this->editor->channelIds($actor))) {
                return false;
            }
            $this->policy->authorizeWrite($actor, $op->result['permission_set'], $task);

            return $this->policy->snapshot($task) == $op->result['snapshot']
                && $this->policy->channelRevisions($ids) === $op->result['channel_revisions'];
        } catch (ApiException|HttpExceptionInterface) {
            return false;
        }
    }

    private function present(ManagementOperation $operation, Admin $actor, ProjectScope $scope): array
    {
        $state = $operation->state;
        $result = $operation->result['output'];
        if ($operation->task_run_id) {
            $run = TaskRun::query()->where('task_id', $operation->task_id)->find($operation->task_run_id);
            $state = match ($run?->status) {
                'pending' => 'queued','running' => 'running','success','completed' => 'succeeded',
                'failed' => 'failed','cancelled' => 'cancelled',default => 'unavailable',
            };
            $result['status'] = $run?->status;
            if ($run?->content_type === 'topic') {
                $result['topic_id'] = $run->topic_id;
            }
            $result += $this->policy->articleResult($actor, $scope, $operation->task_id, $run?->article_id);
        }

        return ['operation_id' => $operation->id, 'operation' => $operation->operation, 'client_request_id' => $operation->client_request_id, 'state' => $state, 'result' => $result];
    }
}
