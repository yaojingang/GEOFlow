<?php

namespace App\Services\Api;

use App\Models\Admin;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\Image;
use App\Models\ImageLibrary;
use App\Models\Keyword;
use App\Models\KeywordLibrary;
use App\Models\ManagementOperation;
use App\Models\ManualPublication;
use App\Models\ManualPublicationAccount;
use App\Models\ManualPublicationPersona;
use App\Models\Title;
use App\Models\TitleGenerationRun;
use App\Models\TitleLibrary;
use App\Models\Topic;
use App\Models\TopicBuildRun;
use App\Models\TopicImportBatch;
use App\Models\UrlChangeRequest;
use App\Models\UrlImportJob;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Admin\ProjectScopedQueryService;
use App\Services\AiWorkspace\AiConversationRepository;
use App\Support\Api\ContentCatalog;
use App\Support\Api\DistributionCatalog;
use App\Support\Api\GovernanceCatalog;
use App\Support\Api\IntelligenceCatalog;
use App\Support\Api\ManagementOperationRegistry;
use App\Support\Api\SiteCatalog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class AccountContent
{
    public function __construct(private ContentAction $actions, private ProjectContextResolver $projects, private ProjectScopedQueryService $queries) {}

    public function scope(Admin $actor): string
    {
        $projects = $this->projects->visibleProjects($actor, true, false)->map(fn ($p) => [$p->id, $p->status, $p->siteKeys(), $p->distributionChannelIds()])->values();

        return hash('sha256', json_encode([AccountSession::signature($actor), $projects], JSON_THROW_ON_ERROR));
    }

    private function input(string $op, array $input): array
    {
        $spec = ContentCatalog::definitions()[$op];
        $route = ContentCatalog::route($spec);
        $fixed = [];
        $form = $input['form'] ?? [];
        $target = $input['target'] ?? [];
        $query = $input['query'] ?? [];
        AccountManagement::fields($input, $spec['method'] === 'GET' ? ['target', 'query', 'offset'] : ['target', 'query', 'form', 'upload']);
        abort_unless(is_array($form) && is_array($target) && is_array($query), 422);
        abort_if(array_intersect(['_token', '_method', '_route', '_signature'], array_keys($form + $query)) || array_intersect_key($form, $query), 422);
        if (isset(GovernanceCatalog::ROUTES[$spec['name']])) {
            AccountManagement::fields($query, GovernanceCatalog::inputs($op, $spec)['query_fields'] ?? []);
        }
        $allowed = ['site', 'project_id', 'context', 'return_to', 'page', 'search', 'list_return', 'from'];
        if ($op === 'content.visibility.terms.refresh') {
            $allowed = [...$allowed, ...SiteCatalog::queryFields($spec['name'])];
        }
        abort_if($spec['method'] !== 'GET' && array_diff(array_keys($query), $allowed), 422);
        if ($spec['name'] === 'articles.batch.export-markdown.download') {
            AccountManagement::fields($target, ['request_id']);
            abort_unless(is_string($target['request_id'] ?? null) && ! $query, 422);
        } else {
            $params = array_diff($route->parameterNames(), ['action']);
            if (isset(SiteCatalog::ROUTES[$spec['name']])) {
                $params = array_map(fn ($key) => $key === 'token' ? 'request_id' : $key, $params);
            }
            AccountManagement::fields($target, $params);
            foreach ($params as $param) {
                if (in_array($param, ['runUuid', 'backupUuid'], true) && isset(GovernanceCatalog::ROUTES[$spec['name']])) {
                    abort_unless(is_string($target[$param] ?? null) && preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $target[$param]), 422);

                    continue;
                }
                if (isset(SiteCatalog::ROUTES[$spec['name']]) && in_array($param, ['themeId', 'page', 'sitePath', 'fileIndex', 'request_id'], true)) {
                    if (! isset($target[$param]) && str_contains($route->uri(), '{'.$param.'?}')) {
                        continue;
                    }
                    $value = $target[$param] ?? null;
                    $pattern = match ($param) {
                        'themeId' => '/^[A-Za-z0-9_-]{1,80}$/D',
                        'fileIndex' => '/^[0-9]{1,9}$/D',
                        'request_id' => '/^[A-Za-z0-9][A-Za-z0-9._-]{7,127}$/D',
                        'page' => '/^[a-z0-9-]{1,60}$/D',
                        'sitePath' => '~^(?!.*(?:^|/)\.{1,2}(?:/|$))[\pL\pN._/-]{1,500}$~uD',
                    };
                    abort_unless((is_string($value) || ($param === 'fileIndex' && is_int($value))) && preg_match($pattern, (string) $value), 422);

                    continue;
                }
                if (in_array($param, ['batchId', 'adaptationId', 'urlChange', 'conversation', 'interaction', 'attachment'], true) || ($param === 'runId' && str_starts_with($spec['name'], 'ai-prompts.'))) {
                    abort_unless(is_string($target[$param] ?? null) && Str::isUuid($target[$param]), 422);

                    continue;
                }
                abort_unless(filter_var($target[$param] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false && ! is_bool($target[$param]), 422);
            }
        }
        $action = Str::afterLast($op, '.');
        if (in_array('action', $route->parameterNames(), true)) {
            $target['action'] = $action;
        }
        if (in_array($spec['name'], ['topics.bulk', 'distribution.city-subsites.batch', 'subsite-contents.articles.batch'], true)) {
            $fixed = ['action' => str_replace('-', '_', $action)];
        }
        if ($spec['name'] === 'site-settings.themes.library') {
            $fixed = ['library_action' => $action];
        }
        if ($spec['name'] === 'manual-publications.browser-connect.decision') {
            $fixed = ['decision' => $action];
        }
        abort_if(array_intersect_key($form + $query, $fixed), 422);
        $form = $fixed + $form;
        $offset = $input['offset'] ?? 0;
        abort_unless(is_int($offset) && $offset >= 0, 422);
        $file = request()->file('image');
        if ($op === 'content.theme-packages.imports.create') {
            abort_unless($file instanceof UploadedFile, 422);
        }
        if ($file || isset($input['upload'])) {
            abort_unless(in_array($op, ManagementOperationRegistry::UPLOADS, true), 422);
            if (is_array($file)) {
                abort_unless(in_array($op, ManagementOperationRegistry::MULTIPLE_UPLOADS, true) && array_is_list($file) && $file, 422);
            }
            $manifest = array_map(function ($item) {
                abort_unless($item instanceof UploadedFile && $item->isValid(), 422);

                return ['name' => $item->getClientOriginalName(), 'sha256' => hash_file('sha256', $item->getRealPath())];
            }, is_array($file) ? $file : [$file]);
            abort_unless(($input['upload'] ?? null) === (is_array($file) ? $manifest : $manifest[0]), 422);
        }

        return compact('spec', 'target', 'form', 'query', 'offset', 'file');
    }

    public function batchTransfer(Admin $actor, string $id, mixed $site): array
    {
        $job = ManagementOperation::query()->where('admin_id', $actor->id)->where('instance_id', app(ManagementInstance::class)->id())
            ->whereIn('operation', ['content.topic-batches.preview', 'content.topic-batches.create'])->where('state', 'succeeded')->where('client_request_id', $id)->firstOrFail();
        $receipt = app(AccountManagement::class)->receipt($actor, 'account', $job);
        $snapshot = array_values($receipt['result']['topic_batch_transfer'] ?? [])[0] ?? null;
        abort_unless(! empty($snapshot['rows']) && $snapshot['site'] === $site && (int) $snapshot['owner_admin_id'] === (int) $actor->id, 404);
        abort_if(now()->greaterThanOrEqualTo($snapshot['expires_at']), 422);

        return $snapshot;
    }

    public function authorizeReceipt(Admin $actor, ManagementOperation $operation): void
    {
        abort_unless(hash_equals($operation->result['scope'], $this->scope($actor)), 403);
        $resources = Crypt::decrypt($operation->result['resources']);
        if (isset($resources['conversation'])) {
            app(AiConversationRepository::class)->findForAdmin($actor, $resources['conversation'], $operation->operation === 'content.workspace.conversations.archive');
        }
        if (isset($resources['ai_version'])) {
            abort_unless($actor->ai_config_access_version === $resources['ai_version'], 403);
        }
        if ($resources['article_ids']) {
            $this->queries->assertArticlesAccessible($actor, $resources['article_ids']);
            $this->queries->assertArticlesAccessible($actor, $resources['article_ids'], true);
        }
        if (isset($resources['publication'])) {
            Gate::forUser($actor)->authorize('view', ManualPublication::query()->findOrFail($resources['publication']));
        }
    }

    public function read(Admin $actor, string $op, array $input): array
    {
        $args = $this->input($op, $input);
        if ($op === 'content.security-settings.open') {
            $this->actions->execute($actor, $args);

            return $this->read($actor, 'content.security.sensitive-words.list', []);
        }
        if ($op === 'content.articles.exports.download') {
            $job = ManagementOperation::query()->where('admin_id', $actor->id)->where('instance_id', app(ManagementInstance::class)->id())
                ->where('state', 'succeeded')->where('operation', 'content.articles.exports.create')->where('client_request_id', $args['target']['request_id'])->firstOrFail();
            abort_unless(hash_equals($job->result['scope'], $this->scope($actor)), 403);
            $export = Crypt::decrypt($job->result['protected']);
            $ids = $export['article_ids'];
            $this->queries->assertArticlesAccessible($actor, $ids);
            abort_unless(Article::query()->whereKey($ids)->count() === count($ids), 403);
            $args['target'] = ['exportToken' => basename(parse_url($export['download_url'], PHP_URL_PATH))];
            parse_str(parse_url($export['download_url'], PHP_URL_QUERY), $args['query']);
        }

        if (in_array($op, ['content.site.permalinks.migration-map', 'content.hosted-sites.permalinks.migration-map'], true)) {
            $this->actions->execute($actor, $args);

            return $this->read($actor, 'content.url-changes.download', ['target' => ['urlChange' => $args['query']['change_id']], 'query' => array_intersect_key($args['query'], ['part' => true]), 'offset' => $args['offset']]);
        }

        return $this->actions->execute($actor, $args);
    }

    public function prepare(Admin $actor, string $set, string $op, array $input, bool $lock): array
    {
        abort_unless($set === 'account', 403);
        $args = $this->input($op, $input);
        $scope = $this->scope($actor);
        $revision = [$scope];
        if (isset(GovernanceCatalog::ROUTES[$args['spec']['name']])) {
            $revision[] = app(GovernanceTargets::class)->revision($op, $args, $lock);
        }
        $form = $args['form'];
        $target = $args['target'];
        $ids = [];
        $intelligence = isset(IntelligenceCatalog::ROUTES[$args['spec']['name']]);
        if (isset(SiteCatalog::ROUTES[$args['spec']['name']])) {
            $revision[] = app(SiteTargets::class)->snapshot($actor, $args, $lock);
        }
        if (isset(DistributionCatalog::ROUTES[$args['spec']['name']])) {
            $revision[] = app(DistributionTargets::class)->snapshot($actor, $args, $lock);
        }
        if ($intelligence) {
            $revision[] = app(IntelligenceTargets::class)->snapshot($actor, $args, $lock);
        }
        if (in_array($args['spec']['name'], ['topics.store', 'topics.bulk', 'topics.batches.store', 'topics.batches.preview', 'topics.settings.save', 'topics.settings.rollback'], true)) {
            $site = $form['site'] ?? $args['query']['site'] ?? null;
            if ($site !== null) {
                abort_unless(is_string($site) && $this->projects->canAccessSiteKey($actor, $site), 403);
            }
        }
        if (str_starts_with($op, 'content.articles.')) {
            $ids = isset($target['articleId']) ? [$target['articleId']] : ($form['article_ids'] ?? []);
            validator(['article_ids' => $ids], ['article_ids' => 'array|max:500', 'article_ids.*' => 'integer|min:1|distinct'])->validate();
            $ids = array_values(array_unique(array_map('intval', $ids)));
            $articleQuery = Article::withTrashed();
            if ($op === 'content.articles.trash.empty') {
                $articleQuery = Article::onlyTrashed();
                abort_if(isset($args['query']['project_id']) || isset($form['project_id']), 422);
            } else {
                $articleQuery->whereKey($ids);
            }
            $project = $args['query']['project_id'] ?? $form['project_id'] ?? null;
            abort_if($project !== null && ! is_string($project) && ! is_int($project), 422);
            $selection = app(AccountTaskPolicy::class)->scope($actor, $project ?? 'all', $lock);
            $rows = $this->queries->applyArticlesScope($articleQuery, $selection)->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
            abort_if($ids && $rows->count() !== count($ids), 403);
            $revision[] = $rows->map(fn ($article) => hash('sha256', serialize($article->getRawOriginal())))->all();
            $ids = $rows->modelKeys();
        }
        $library = match (explode('.', $op)[1]) {
            'image-libraries' => ImageLibrary::class,'keyword-libraries' => KeywordLibrary::class,default => TitleLibrary::class,
        };
        foreach (['authorId' => Author::class, 'categoryId' => Category::class, 'libraryId' => $library, 'imageId' => Image::class,
            'topic' => Topic::class, 'batch' => TopicImportBatch::class, 'run' => TopicBuildRun::class, 'runId' => TitleGenerationRun::class,
            'manualPublicationId' => ManualPublication::class, 'accountId' => ManualPublicationAccount::class, 'personaId' => ManualPublicationPersona::class,
            'urlChange' => UrlChangeRequest::class, 'jobId' => UrlImportJob::class] as $key => $model) {
            if ($intelligence || ! isset($target[$key])) {
                continue;
            }
            $query = $key === 'topic' ? Topic::withTrashed() : $model::query();
            $record = $query->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($target[$key]);
            if ($key === 'jobId') {
                abort_unless((int) $record->model_access_admin_id === (int) $actor->id, 404);
            }
            if ($key === 'runId') {
                abort_unless((int) ($record->model_access_admin_id ?? $record->created_by_admin_id) === (int) $actor->id && (int) $record->title_library_id === (int) $target['libraryId'], 404);
            }
            if ($key === 'imageId') {
                abort_unless((int) $record->library_id === (int) $target['libraryId'], 404);
            }
            if (in_array($key, ['topic', 'batch', 'run'], true)) {
                abort_unless($this->projects->canAccessSiteKey($actor, $record->site_key), 403);
                if ($key !== 'topic') {
                    abort_unless($actor->isSuperAdmin() || $record->owner_admin_id == $actor->id, 403);
                }
            }
            if ($key === 'manualPublicationId') {
                $ability = $op === 'content.manual-publications.update' ? 'update' : ($record->isReopenTransition((string) ($form['target_status'] ?? '')) ? 'reopen' : 'transition');
                Gate::forUser($actor)->authorize($ability, $record);
            }
            if ($key === 'urlChange') {
                abort_unless((int) $record->admin_id === (int) $actor->id, 403);
            }
            if ($key === 'topic') {
                Gate::forUser($actor)->authorize(match ($op) {
                    'content.topics.trash' => 'delete','content.topics.restore' => 'restore','content.topics.approve' => 'approve',
                    'content.topics.update','content.topics.revisions.restore' => 'update',default => 'publish',
                }, $record);
            }
            $revision[] = $record->getRawOriginal();
        }
        foreach (['keyword_ids' => Keyword::class, 'image_ids' => Image::class, 'title_ids' => Title::class] as $field => $model) {
            if (! isset($form[$field], $target['libraryId'])) {
                continue;
            }
            validator([$field => $form[$field]], [$field => 'array', $field.'.*' => 'integer|min:1'])->validate();
            $revision[] = $model::query()->where('library_id', $target['libraryId'])->whereKey((array) $form[$field])->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->map(fn ($row) => $row->getRawOriginal())->all();
        }

        return ['scope' => $scope, 'resources' => ['article_ids' => $ids, 'conversation' => $target['conversation'] ?? null, 'ai_version' => $intelligence ? $actor->ai_config_access_version : null, 'publication' => $target['manualPublicationId'] ?? null], 'revision' => $revision, 'impact' => ['target' => $target, 'article_ids' => $ids, 'fields' => array_keys($form),
            'selection' => array_intersect_key($form, array_flip(['next_status', 'role', 'project_scope_mode', 'project_ids', 'ai_config_mode', 'scopes', 'expires_at', 'instance_id', 'plan_id', 'plan_sha256', 'allow_maintenance', 'confirm_host_access', 'recovery_point_id', 'client_request_id', 'action', 'target_status', 'status', 'review_status', 'topic_ids', 'image_ids', 'title_ids', 'keyword_ids', 'site', 'model_id', 'after', 'decision', 'channel_ids', 'item_ids', 'subsite_ids', 'target_subsite_id', 'adcodes', 'target_ids', 'campaign_id', 'source_site_key', 'site_key', 'change_id', 'impact_fingerprint', 'force_stale_operations', 'force_stale_sending', 'library_action', 'theme_ids', 'theme_id', 'active_theme', 'appearance_revision', 'trusted_source', 'run_id', 'topic_id', 'enabled', 'admin_base_path'])),
            'upload' => $input['upload'] ?? null, 'validation' => 'Business rules and resource authorization run again on submission.'],
            'execute' => function () use ($actor, $args, $op, $ids) {
                $output = $this->actions->execute($actor, $args);
                if ($op === 'content.articles.exports.create') {
                    $output['article_ids'] = $ids;
                }

                return $output;
            }];
    }
}
