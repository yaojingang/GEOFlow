<?php

namespace App\Services\Api;

use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\ManagementOperation;
use App\Services\GeoFlow\ArticleAiOptimizationException;
use App\Services\SystemUpdater\RecoveryState;
use App\Support\Api\ContentCatalog;
use App\Support\Api\GovernanceCatalog;
use App\Support\Api\ManagementOperationRegistry;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AccountManagement
{
    public const READS = [
        'lead-forms.list', 'lead-forms.show', 'lead-forms.create-schema', 'lead-forms.edit-schema', 'leads.list', 'leads.show',
        'optimization.status', 'optimization.candidate', 'account.show', 'account.recent.list', 'browser-clients.list',
        'leads.export', 'projects.index', 'projects.get', 'projects.options', 'members.list', 'tasks.options', 'tasks.trash', 'tasks.health', 'tasks.jobs', 'tasks.workers', 'tasks.readiness', 'tasks.form'];

    public const WRITES = [
        'lead-forms.create', 'lead-forms.update', 'lead-forms.status.update', 'lead-forms.delete', 'leads.update',
        'optimization.start', 'optimization.apply', 'optimization.rollback', 'optimization.cancel',
        'account.profile.update', 'account.password.update', 'account.welcome.dismiss', 'account.locale.update', 'browser-clients.revoke',
        'projects.create', 'projects.update', 'projects.archive', 'projects.restore', 'members.add', 'members.quick-client', 'members.export', 'members.remove', 'tasks.create', 'tasks.edit', 'topics.create', 'topics.edit', 'tasks.start', 'tasks.stop', 'tasks.delete', 'tasks.restore'];

    public function __construct(private ManagementInstance $instance, private AccountProjects $projects, private AccountTasks $tasks) {}

    public function catalog(Admin $actor, string $set): array
    {
        $result = [];
        foreach ([...self::READS, ...self::WRITES] as $op) {
            $write = in_array($op, self::WRITES, true);
            if ($set === 'tasks' && ! in_array(explode('.', $op)[0], ['projects', 'members', 'tasks', 'topics'], true)) {
                continue;
            }
            if ($op === 'leads.export' && $set !== 'account') {
                continue;
            }
            $permission = match (true) {
                str_starts_with($op, 'lead-forms.') => 'lead_forms.manage',
                $op === 'leads.update' => 'leads.manage',
                str_starts_with($op, 'leads.') => 'leads.view',
                str_starts_with($op, 'optimization.') => 'articles.manage',
                str_starts_with($op, 'browser-clients.') => 'browser_clients.manage',
                str_starts_with($op, 'account.') => null,
                in_array($op, ['projects.index', 'projects.get', 'members.list'], true) => 'projects.view',
                str_starts_with($op, 'projects.') => 'projects.manage',
                str_starts_with($op, 'members.') => 'projects.members.manage',
                default => 'tasks.manage',
            };
            if (in_array($op, AccountPersonal::V3, true) && ! config('geoflow.admin_ui_v3_enabled')) {
                continue;
            }
            if (($permission !== null && ! $actor->hasPermission($permission)) || ($actor->usesAssignedProjectScope() && in_array($op, ['projects.create', 'members.add'], true))) {
                continue;
            }
            if ($write && ($set === 'read' || ($set !== 'account' && $permission !== 'tasks.manage'))) {
                continue;
            }
            $result[$op] = $write ? 'preview_required' : 'read';
        }

        $catalog = AccountRollout::filter($actor, $result + ContentCatalog::available($actor, $set));
        if ((app(RecoveryState::class)->snapshot()['phase'] ?? null) === 'http_ready') {
            return array_intersect_key($catalog, array_flip(GovernanceCatalog::HELD_ACTIONS));
        }

        return $catalog;
    }

    public static function fields(array $data, array $allowed): void
    {
        $bad = array_diff(array_keys($data), $allowed);
        if ($bad) {
            throw ValidationException::withMessages(['input' => '不支持的字段 '.implode(', ', $bad)]);
        }
    }

    public function dispatch(Request $request): array
    {
        abort_if($request->query(), 422);
        if ($request->isJson()) {
            $body = $request->all();
        } else {
            self::fields($request->all(), ['envelope', 'image']);
            abort_unless($request->hasFile('image') && is_string($request->input('envelope')), 422);
            $body = json_decode($request->input('envelope'), true);
            abort_unless(is_array($body) && in_array($body['action'] ?? null, ManagementOperationRegistry::UPLOADS, true), 422);
        }
        self::fields($body, ['action', 'input', 'plan', 'mode']);
        $payload = validator($body, ['action' => ['required', 'string'], 'mode' => ['required', 'in:read,preview,apply'], 'input' => ['present', 'array'], 'plan' => ['required_if:mode,apply', 'prohibited_unless:mode,apply', 'string', 'max:160']])->validate();
        $actor = $request->attributes->get('account_actor');
        $token = $request->attributes->get('api_auth')->token;
        $op = $payload['action'];
        $input = $payload['input'];
        $mode = $payload['mode'];
        $set = $token['scopes'][1];
        $entry = $this->catalog($actor, $set)[$op] ?? null;
        abort_unless($entry, 403);
        abort_if(($entry === 'read') !== ($mode === 'read'), 422);
        $handler = match (explode('.', $op)[0]) {
            'content' => app(AccountContent::class),
            'projects','members' => $this->projects,
            'leads','lead-forms' => app(AccountLeads::class),
            'optimization' => app(AccountOptimizations::class),
            'account','browser-clients' => app(AccountPersonal::class),
            'tasks','topics' => $this->tasks,
        };
        $request->attributes->set('account_action', $op);
        try {
            if ($mode === 'read') {
                return $handler->read($actor, $op, $input);
            }
            if ($mode === 'preview') {
                $draft = $handler->prepare($actor, $set, $op, $input, false);
                $nonce = (string) Str::uuid();
                $expiry = now()->addMinutes(5)->timestamp;
                $mac = $this->mac($token['id'], $nonce, $expiry, $op, $input, $draft['revision']);

                return ['action' => $op, 'allowed' => true, 'impact' => $draft['impact'], 'expires_at' => $expiry, 'plan' => "$nonce.$expiry.$mac"];
            }
            $id = $request->header('X-Client-Request-Id');
            if (! is_string($id) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{7,127}$/D', $id) || $request->hasHeader('X-Idempotency-Key')) {
                abort(422);
            }

            $result = DB::transaction(function () use ($handler, $op, $input, $request, $payload, $id) {
                [$actor,$token] = app(AccountSession::class)->authenticate($request->bearerToken(), true);
                $set = $token['scopes'][1];
                abort_unless(isset($this->catalog($actor, $set)[$op]), 403);
                $identity = ['instance_id' => $this->instance->id(), 'admin_id' => $actor->id, 'client_request_id' => $id];
                $hash = hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), config('app.key'));
                $existing = ManagementOperation::query()->where($identity)->first();
                if ($existing) {
                    if (! hash_equals($existing->request_hash, $hash)) {
                        throw new ApiException('client_request_conflict', '请求号已被占用', 409);
                    }

                    if ($existing->state === 'failed') {
                        $request->attributes->set('account_action_failed', true);
                    }

                    return $this->receipt($actor, $set, $existing) + ['replayed' => true];
                }
                [$nonce,$expiry,$mac] = array_pad(explode('.', $payload['plan'], 3), 3, '');
                if (! Str::isUuid($nonce) || ! ctype_digit($expiry) || ManagementOperation::query()->whereKey($nonce)->exists()) {
                    throw new ApiException('stale_plan', '计划无效或已用', 409);
                }
                $draft = $handler->prepare($actor, $set, $op, $input, true);
                if ((int) $expiry <= now()->timestamp || ! hash_equals($this->mac($token['id'], $nonce, (int) $expiry, $op, $input, $draft['revision']), $mac)) {
                    throw new ApiException('stale_plan', '计划过期或范围已变化，请重新预演', 409);
                }
                // Publish the reservation before remote calls so channel leases and in-flight work are visible.
                if (str_starts_with($op, 'content.link-pool.') || in_array($op, [
                    'content.system-updates.check', 'content.updater.bootstrap.prepare', 'content.updater.bootstrap.verify', 'content.updater.plan', 'content.updater.operations.create',
                    'content.visibility.search', 'content.visibility.terms.refresh', 'content.theme-replications.package.build', 'content.theme-packages.imports.install',
                    'content.theme-packages.imports.create', 'content.theme-packages.exports.create',
                    'content.channels.update', 'content.channels.package.download', 'content.channels.secret.reveal', 'content.channels.health',
                    'content.channels.jobs.retry', 'content.channels.jobs.update', 'content.channels.jobs.delete',
                    'content.channels.settings-sync.apply', 'content.channels.settings-sync.selected.apply', 'content.channels.settings-sync.all.apply',
                    'content.channels.frontend.refresh', 'content.hosted-sites.preflight', 'content.hosted-sites.activate', 'content.hosted-sites.indexing', 'content.city-subsites.wildcard.check',
                    'content.workspace.messages.create', 'content.prompt-tests.create', 'content.prompt-tests.diagnose', 'content.ai-models.test', 'content.ai-sources.test', 'content.ai-sources.bindings.test'], true)) {
                    $operation = ManagementOperation::query()->create($identity + [
                        'id' => $nonce, 'operation' => $op, 'request_hash' => $hash, 'required_scopes' => [AccountSession::MARKER, 'account.actions'],
                        'state' => 'running', 'result' => ['protected' => Crypt::encrypt([]), 'scope' => $draft['scope'], 'resources' => Crypt::encrypt($draft['resources']), 'set' => $set],
                    ]);

                    return fn () => $this->complete($operation, $draft['execute'], $request);
                }
                try {
                    $output = ($draft['execute'])();
                } catch (ArticleAiOptimizationException $error) {
                    // The coordinator commits a stale candidate before reporting the conflict.
                    if ($op === 'optimization.apply' && $error->errorCode() === 'article_ai_optimization_stale') {
                        return $error;
                    }
                    throw $error;
                }
                $failed = $handler instanceof AccountContent && (($output['outcome'] ?? null) === 'rejected' || ($output['failed_count'] ?? 0) > 0);
                if ($failed) {
                    $request->attributes->set('account_action_failed', true);
                }
                $private = $this->extractPrivate($output);
                $stored = $handler instanceof AccountContent ? ['protected' => Crypt::encrypt($output), 'scope' => $draft['scope'], 'resources' => Crypt::encrypt($draft['resources'])] : ['output' => $output];
                $operation = ManagementOperation::query()->create($identity + [
                    'id' => $nonce, 'operation' => $op, 'request_hash' => $hash, 'required_scopes' => [AccountSession::MARKER, 'account.actions'],
                    'state' => $failed ? 'failed' : 'succeeded', 'task_id' => $output['task_id'] ?? null,
                    'result' => $stored + ['set' => $set],
                ]);

                $receipt = $this->present($operation);
                $receipt['result'] += $private;

                return $receipt + ['replayed' => false];
            });
            if ($result instanceof \Closure) {
                return $result();
            }
            if ($result instanceof ArticleAiOptimizationException) {
                throw $result;
            }

            return $result;
        } catch (ArticleAiOptimizationException $e) {
            throw new ApiException($e->errorCode(), __('admin.articles.ai_optimization.request_failed'), $e->httpStatus());
        } catch (DomainException $e) {
            throw new ApiException('action_rejected', $e->getMessage(), 422);
        }
    }

    private function complete(ManagementOperation $operation, \Closure $execute, Request $request): array
    {
        try {
            $output = $execute();
        } catch (\Throwable $error) {
            $operation->update(['state' => 'failed']);
            $request->attributes->set('account_action_failed', true);
            throw $error;
        }
        $failed = ($output['outcome'] ?? null) === 'rejected' || ($output['failed_count'] ?? 0) > 0;
        if ($failed) {
            $request->attributes->set('account_action_failed', true);
        }
        $private = $this->extractPrivate($output);
        $operation->update(['state' => $failed ? 'failed' : 'succeeded', 'result' => ['protected' => Crypt::encrypt($output)] + $operation->result]);

        $receipt = $this->present($operation);
        $receipt['result'] += $private;

        return $receipt + ['replayed' => false];
    }

    private function extractPrivate(array &$output): array
    {
        $private = array_intersect_key($output, array_flip(['one_time_secret', 'one_time_file']));
        unset($output['one_time_secret'], $output['one_time_file']);

        return $private;
    }

    private function mac(int $token, string $nonce, int $expiry, string $op, array $input, array $revision): string
    {
        return hash_hmac('sha256', json_encode([$this->instance->id(), $token, $nonce, $expiry, $op, $input, $revision], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function receipt(Admin $actor, string $set, ManagementOperation $operation): array
    {
        abort_unless(isset($this->catalog($actor, $set)[$operation->operation]), 403);
        if ($operation->result['set'] === 'account' && $set !== 'account') {
            abort(403);
        }
        if (str_starts_with($operation->operation, 'content.')) {
            app(AccountContent::class)->authorizeReceipt($actor, $operation);

            return $this->present($operation);
        }
        $data = $operation->result['output'];
        if (str_starts_with($operation->operation, 'optimization.')) {
            app(AccountOptimizations::class)->article($actor, $data);
        } elseif ($operation->operation === 'leads.update') {
            app(AccountLeads::class)->submission($actor, $data);
        } elseif (isset($data['project_id'])) {
            $scope = app(AccountTaskPolicy::class)->scope($actor, $data['project_id']);
        }
        if ($operation->task_id) {
            $this->tasks->target($actor, $scope, $operation->task_id, $operation->operation === 'tasks.delete', false);
        }

        return $this->present($operation);
    }

    private function present(ManagementOperation $operation): array
    {
        $result = isset($operation->result['protected']) ? Crypt::decrypt($operation->result['protected']) : $operation->result['output'];
        if (in_array($operation->operation, ['content.theme-packages.exports.create', 'content.theme-packages.imports.create'], true)) {
            unset($result['package_handle']);
        }
        if ($operation->operation === 'content.articles.exports.create') {
            unset($result['download_url']);
        }

        return ['operation_id' => $operation->id, 'operation' => $operation->operation, 'client_request_id' => $operation->client_request_id, 'state' => $operation->state, 'result' => $result];
    }
}
