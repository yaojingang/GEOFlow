<?php

use App\Ai\Agents\MarkdownContentWriterAgent;
use App\Models\Admin;
use App\Models\AiModel;
use App\Models\Article;
use App\Models\Author;
use App\Models\Category;
use App\Models\ChinaRegion;
use App\Models\CitySubsiteConfig;
use App\Models\DistributionChannel;
use App\Models\DistributionChannelSecret;
use App\Models\KnowledgeBase;
use App\Models\KnowledgeChunk;
use App\Models\LeadForm;
use App\Models\LeadSubmission;
use App\Models\ManualPublication;
use App\Models\ProjectMember;
use App\Models\Prompt;
use App\Models\SiteSetting;
use App\Models\SiteThemeBinding;
use App\Models\Task;
use App\Models\ThemeWorkspace;
use App\Models\Title;
use App\Models\TitleLibrary;
use App\Models\Topic;
use App\Models\TopicImportBatch;
use App\Models\UrlChangeRequest;
use App\Models\UrlImportJob;
use App\Services\Admin\ProjectService;
use App\Services\AiWorkspace\AiConversationRepository;
use App\Services\Api\ThemeRevisionStorage;
use App\Services\Api\ThemeWorkspaceService;
use App\Services\BrowserOperations\DeviceAuthorizationService;
use App\Services\CitySubsites\CitySubsiteManagerService;
use App\Services\GeoFlow\AiExecutionContextFactory;
use App\Services\GeoFlow\DistributionOrchestrator;
use App\Services\GeoFlow\DistributionPublisherInterface;
use App\Services\GeoFlow\DistributionPublisherManager;
use App\Services\Site\UrlChangeService;
use App\Services\Topics\TopicGenerationService;
use App\Services\Topics\TopicService;
use App\Services\Topics\TopicThemeCompatibility;
use App\Support\Api\ContentCatalog;
use App\Support\GeoFlow\ApiKeyCrypto;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Browser\AccountOptimizationFixture;

$app = require __DIR__.'/article_workflow_bootstrap.php';
if (getenv('GEOFLOW_TEST_BATCH_A') === '1' && getenv('GEOFLOW_TEST_PG_PORT')) {
    $app->booting(function (): void {
        $port = (int) getenv('GEOFLOW_TEST_PG_PORT');
        $secret = (string) getenv('GEOFLOW_TEST_PG_SECRET');
        if ($port < 1024 || $port > 65535 || ! preg_match('/^[a-f0-9]{48}$/D', $secret)) {
            throw new RuntimeException('Invalid disposable PostgreSQL instance.');
        }
        config(['database.default' => 'pgsql', 'queue.batching.database' => 'pgsql', 'queue.failed.database' => 'pgsql', 'database.connections.pgsql.host' => getenv('GEOFLOW_TEST_REPLICA') ? 'database' : '127.0.0.1',
            'database.connections.pgsql.port' => getenv('GEOFLOW_TEST_REPLICA') ? 5432 : $port, 'database.connections.pgsql.database' => 'batch_a',
            'database.connections.pgsql.username' => 'fixture', 'database.connections.pgsql.password' => $secret]);
    });
}
$app->booted(function () use ($app): void {
    config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 900]);
    if (getenv('GEOFLOW_TEST_BATCH_FINISH')) {
        config(['queue.connections.redis' => config('queue.connections.database')]);
    }
    if (getenv('GEOFLOW_TEST_REPLICA')) {
        config(['queue.default' => 'redis', 'queue.connections.redis' => (require config_path('queue.php'))['connections']['redis']]);
        Http::allowStrayRequests(['http://receiver.test:8787/geoflow-agent/v1/*', 'http://wordpress.test/wp-json/*', 'http://inference.test:8080/v1/chat/completions', 'http://inference.test:8080/v1/responses']);
        Event::listen(RequestHandled::class, function (RequestHandled $event) {
            $row = [getenv('GEOFLOW_TEST_REPLICA'), $event->request->route()?->getActionMethod(), $event->response->getStatusCode()];
            file_put_contents(storage_path('replicas.jsonl'), json_encode($row, JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
        });

        return;
    }
    $sink = Mockery::mock(DistributionPublisherInterface::class);
    $sink->shouldReceive('publish')->andReturnUsing(function ($delivery, array $payload): array {
        file_put_contents(storage_path('receiver.jsonl'), json_encode([$delivery->article_id, $delivery->distribution_channel_id], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);

        return ['remote_id' => 'test-only', 'remote_url' => 'https://receiver.invalid/post'];
    });
    if (getenv('GEOFLOW_TEST_BATCH_D') === '1') {
        $sink->shouldReceive('health', 'syncSiteSettings', 'update', 'delete')->andReturn(['ok' => true, 'remote_id' => 'fixture', 'remote_url' => 'https://receiver.invalid/post']);
    }
    $manager = Mockery::mock(DistributionPublisherManager::class);
    $manager->shouldReceive('forChannel')->andReturn($sink);
    $app->instance(DistributionPublisherManager::class, $manager);
});
if (getenv('GEOFLOW_TEST_BATCH_B') === '1') {
    if (is_file(storage_path('denial-matrix'))) {
        // Each denial is independent. The normal lifecycle scenarios keep cumulative limits.
        $app->booting(fn () => config(['cache.limiter' => 'array']));
    }
    $public = storage_path('app/public');
    if (! file_exists($public.'/build')) {
        symlink(public_path('build'), $public.'/build');
    }
    if (! file_exists($public.'/assets')) {
        symlink(public_path('assets'), $public.'/assets');
    }
    $app->usePublicPath($public);
}
if (getenv('GEOFLOW_TEST_CONTENT_SCENARIOS') === '1') {
    $app->booted(function () {
        MarkdownContentWriterAgent::fake(['## Batch B generated'])->preventStrayPrompts();
    });
}
if (getenv('GEOFLOW_TEST_BATCH_D') === '1') {
    $app->booting(fn () => config(['cache.limiter' => 'array']));
    require __DIR__.'/account_distribution.php';
    $app->booted([AccountDistributionFixture::class, 'isolate']);
}
if (getenv('GEOFLOW_TEST_BATCH_G') === '1') {
    $app->booting(function () {
        $file = storage_path('release.json');
        config(['cache.limiter' => getenv('GEOFLOW_TEST_REPLICA') ? 'redis' : 'array', 'geoflow.account_rollout' => is_file($file) ? file_get_contents($file) : '']);
    });
}
if (getenv('GEOFLOW_TEST_BATCH_F') === '1') {
    $app->booting(fn () => config(['cache.limiter' => 'array', 'geoflow.recovery_contract_required' => true,
        'geoflow.recovery_control_directory' => storage_path('control'), 'geoflow.update_center_enabled' => true, 'geoflow.update_require_admin_password' => true]));
    require __DIR__.'/account_governance.php';
    $app->booted([AccountGovernanceFixture::class, 'isolate']);
}
if (getenv('GEOFLOW_TEST_BATCH_E') === '1') {
    $app->booting(fn () => config(['cache.limiter' => 'array']));
    require __DIR__.'/account_site.php';
    $app->booted([AccountSiteFixture::class, 'isolate']);
}
if (getenv('GEOFLOW_TEST_BATCH_C') === '1') {
    $app->booting(fn () => config(['cache.limiter' => 'array']));
    require __DIR__.'/account_intelligence.php';
    $app->booted([AccountIntelligenceFixture::class, 'isolate']);
}
if (PHP_SAPI === 'cli-server' || (PHP_SAPI === 'fpm-fcgi' && getenv('GEOFLOW_TEST_REPLICA'))) {
    if (getenv('GEOFLOW_TEST_LOAD_PROJECTS')) {
        $app->booted(function () {
            $queries = 0;
            DB::listen(function () use (&$queries) {
                $queries++;
            });
            Event::listen(RequestHandled::class, function () use (&$queries) {
                file_put_contents(storage_path('profile.jsonl'), json_encode([$queries, memory_get_peak_usage(true)], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND);
            });
        });
    }
    // Simulate loss of the HTTP body only after the real controller has committed.
    $request = Request::capture();
    if ($request->header('X-Client-Request-Id') === 'pilot-enqueue-lost') {
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $response = $kernel->handle($request);
        $response->setContent('')->send();
        $kernel->terminate($request, $response);

        return;
    }
    $app->handleRequest($request);

    return;
}
$app->make(Kernel::class)->bootstrap();
if (($argv[1] ?? '') === 'replica-worker' && getenv('GEOFLOW_TEST_REPLICA')) {
    exit(Artisan::call('queue:work', [
        'connection' => 'redis', '--queue' => 'geoflow,distribution,default',
        '--stop-when-empty' => true, '--tries' => 1, '--sleep' => 0, '--max-jobs' => 12,
    ]));
}
if (getenv('GEOFLOW_TEST_BATCH_D') === '1' && ($argv[1] ?? '') === 'distribution') {
    AccountDistributionFixture::work($argv[2]);
    exit;
}
if (getenv('GEOFLOW_TEST_BATCH_E') === '1' && ($argv[1] ?? '') === 'site') {
    AccountSiteFixture::work($argv[2]);
    exit;
}
if (getenv('GEOFLOW_TEST_BATCH_B') === '1' && ($argv[1] ?? '') === 'visibility') {
    $actor = Admin::query()->findOrFail($argv[2]);
    $super = Admin::query()->where('role', 'super_admin')->firstOrFail();
    $publication = ManualPublication::query()->forceCreate(['type' => 'comment', 'platform' => 'zhihu', 'content' => 'Assigned only', 'content_fingerprint' => str_repeat('a', 64), 'identity_snapshot' => [], 'assigned_admin_id' => $actor->id, 'status' => 'draft', 'revision' => 1]);
    $topics = app(TopicService::class);
    $input = ['title' => 'VisibleGuide', 'intro' => 'PublishedIntro', 'template_key' => 'default', 'articles' => Article::query()->whereIn('slug', ['geo-first', 'geo-second'])->get()->map(fn ($a) => ['article_id' => $a->id, 'reason' => 'Source', 'group' => 'Guide'])->all()];
    $topic = $topics->create('primary', $input, $super->id);
    $topics->publish($topic, 1, $super->id);
    $topics->save($topic->fresh(), array_replace($input, ['title' => 'WorkingGuide', 'intro' => 'PrivateIntro']), 1);
    echo json_encode(['topic' => $topic->id, 'publication' => $publication->id], JSON_THROW_ON_ERROR);
    exit;
}
if (getenv('GEOFLOW_TEST_BATCH_B') === '1' && ($argv[1] ?? '') === 'denials') {
    touch(storage_path('denial-matrix'));
    $actor = Admin::query()->findOrFail($argv[2]);
    $super = Admin::query()->where('role', 'super_admin')->firstOrFail();
    $publication = ManualPublication::query()->forceCreate(['type' => 'comment', 'platform' => 'zhihu', 'content' => 'Assigned only', 'content_fingerprint' => str_repeat('a', 64), 'identity_snapshot' => [], 'assigned_admin_id' => $super->id]);
    $change = UrlChangeRequest::query()->create(['admin_id' => $super->id, 'auth_version' => 1, 'operation' => 'primary', 'old_value' => 'old', 'new_value' => 'new', 'status' => 'checking', 'versions' => [], 'sites' => [], 'progress' => [], 'summary' => []]);
    $outside = Article::query()->create(['title' => 'BetaOnlyArticle', 'slug' => 'beta-only', 'content' => 'Private', 'category_id' => 1, 'author_id' => 1, 'project_id' => (int) $argv[3], 'status' => 'published', 'review_status' => 'approved', 'published_at' => now()]);
    $denied = [];
    foreach (ContentCatalog::definitions() as $op => $spec) {
        if (! isset(ContentCatalog::ROUTES[$spec['name']])) {
            continue;
        }
        $route = ContentCatalog::route($spec);
        $allow = true;
        foreach ($route->gatherMiddleware() as $guard) {
            if (str_starts_with($guard, 'admin.permission:')) {
                $allow = $allow && $actor->hasPermission(explode(':', $guard)[1]);
            }
            if ($guard === 'admin.super') {
                $allow = $allow && $actor->canManageProtectedWorkflows();
            }
        }
        if (! $actor->isSuperAdmin() && in_array($spec['name'], ['manual-publications.create', 'manual-publications.edit', 'manual-publications.store', 'manual-publications.update', 'topics.settings.save', 'topics.settings.rollback'], true)) {
            $allow = false;
        }
        if ($allow) {
            continue;
        }
        $params = [];
        foreach ($route->parameterNames() as $key) {
            $params[$key] = match ($key) {
                'urlChange' => $change->id,'manualPublicationId' => $publication->id,'action' => Str::afterLast($op, '.'),
                'exportToken' => str_repeat('a', 40),default => 1,
            };
        }
        $denied[substr($op, 8)] = [substr(route($route->getName(), $params, false), strlen('/'.getenv('ADMIN_BASE_PATH'))), $spec['method']];
    }
    echo json_encode(['denied' => $denied, 'article' => $outside->id, 'publication' => $publication->id], JSON_THROW_ON_ERROR);
    exit;
}
if (getenv('GEOFLOW_TEST_CONTENT_SCENARIOS') === '1' && ($argv[1] ?? '') === 'content-fixture') {
    $actor = Admin::query()->findOrFail($argv[2]);
    $result = match ($argv[3]) {
        'reset-fixture-cache' => Cache::flush(),
        'device' => app(DeviceAuthorizationService::class)->create('B browser')['user_code'],
        'quality' => (function () use ($actor, $argv) {
            [$article,$model,$check] = AccountOptimizationFixture::make($actor, (int) $argv[4]);
            $check->forceFill(['decision' => 'needs_review', 'score' => 80, 'issues' => [], 'execution_meta' => ['workflow_apply' => ['status' => 'failed']]])->save();

            return $article->id;
        })(),
        'theme' => (function () use ($actor) {
            $theme = 'geoflow-template-01-ink-editorial';
            SiteSetting::query()->updateOrCreate(['setting_key' => 'active_theme'], ['setting_value' => $theme]);
            $contents = app(ThemeWorkspaceService::class)->sourceContents($theme, 'builtin');
            unset($contents['resources/views/site/topics/show.blade.php']);
            $workspace = ThemeWorkspace::query()->create(['id' => (string) Str::uuid(), 'instance_id' => (string) Str::uuid(), 'admin_id' => $actor->id, 'site_key' => 'primary', 'theme_id' => $theme, 'source' => 'builtin', 'state' => 'draft']);
            $base = app(ThemeRevisionStorage::class)->create($workspace->id, $theme, $contents, []);
            SiteThemeBinding::query()->create(['site_key' => 'primary', 'theme_id' => $theme, 'revision_id' => $base->id, 'settings' => [], 'lock_version' => 1]);
            $compat = app(TopicThemeCompatibility::class);
            $next = $compat->ensure('primary', $actor);
            $state = $compat->rollbackState('primary');

            return $state['binding_version'];
        })(),
        'report' => (function () {
            $change = UrlChangeRequest::query()->firstOrFail();
            for ($i = 0; $i < 20 && $change->refresh()->status === 'checking'; $i++) {
                app(UrlChangeService::class)->checkSegment($change);
            }

            return $change->refresh()->status;
        })(),
        'url-result' => (function () {
            $job = UrlImportJob::query()->firstOrFail();
            $job->update(['status' => 'completed', 'result_json' => json_encode(['page' => ['title' => 'Sample site', 'text' => 'Fixture text'], 'analysis' => ['keywords' => ['sample', 'workflow'], 'titles' => ['Sample title']]])]);

            return $job->id;
        })(),
        'ai' => (function () {
            $kb = KnowledgeBase::query()->create(['name' => 'Knowledge', 'content' => 'GEO source', 'usage_count' => 0, 'risk_level' => 'low', 'review_status' => 'reviewed']);
            KnowledgeChunk::query()->create(['knowledge_base_id' => $kb->id, 'chunk_index' => 0, 'content' => 'GEO source', 'chunk_title' => 'GEO']);

            return $kb->id;
        })(),
        'pending' => (function () use ($actor, $argv) {
            $topic = Topic::query()->findOrFail($argv[4]);

            return app(TopicService::class)->publish($topic, $topic->draft_version, $actor->id, true, (string) Str::uuid())->id;
        })(),
        'failed-batch' => (function () use ($argv) {
            $batch = TopicImportBatch::query()->findOrFail($argv[4]);
            $rows = $batch->rows;
            $rows[0]['status'] = 'failed';
            $batch->update(['rows' => $rows]);

            return $batch->id;
        })(),
        'run' => (function () use ($actor, $argv) {
            $topic = Topic::query()->findOrFail($argv[4]);
            $run = app(TopicGenerationService::class)->prepare($actor, 'primary', ['title' => $topic->title, 'model_id' => (int) $argv[5], 'suggestion_only' => true, 'after' => 'draft_only'], (string) Str::uuid(), $topic);
            $run->update(['status' => $argv[6], 'result' => ['intro' => 'New introduction']]);

            return $run->id;
        })(),
    };
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit;
}
if (getenv('GEOFLOW_TEST_BATCH_FINISH') && ($argv[1] ?? '') === 'candidate') {
    AccountOptimizationFixture::candidate((int) $argv[2]);
    exit;
}

if (($argv[1] ?? '') === 'work') {
    if (getenv('GEOFLOW_TEST_BATCH_A') === '1') {
        $sources = Article::query()->whereIn('slug', ['geo-first', 'geo-second'])->orderBy('id')->get();
        $first = $sources->first();
        $text = $first->content;
        $fact = ['article_id' => $first->id, 'field' => 'content', 'start' => 0, 'end' => mb_strlen($text), 'text' => $text, 'sha256' => hash('sha256', $text)];
        $output = ['intro' => 'GEO 导读', 'summary' => ['one_sentence' => 'GEO Summary', 'facts' => [['text' => 'GEO fact', 'article_ids' => [$first->id], 'evidence' => [$fact]]]], 'tags' => ['GEO'], 'articles' => $sources->map(fn ($a) => ['article_id' => $a->id, 'group' => '阅读', 'reason' => 'GEO 来源'])->all()];
        MarkdownContentWriterAgent::fake([json_encode($output, JSON_THROW_ON_ERROR), json_encode(['supported' => true, 'unsupported_fields' => []])])->preventStrayPrompts();
    }
    foreach (['geoflow', 'default', 'distribution'] as $queue) {
        Artisan::call('queue:work', ['connection' => 'database', '--queue' => $queue, '--stop-when-empty' => true, '--max-jobs' => 6, '--sleep' => 0, '--tries' => 1]);
        echo Artisan::output();
    }

    return;
}
Artisan::call('migrate', ['--force' => true]);
// The application's minimal SQLite test schema omits the PostgreSQL audit table.
if (! Schema::hasTable('admin_activity_logs')) {
    Schema::create('admin_activity_logs', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('admin_id')->nullable();
        $table->string('admin_username', 50);
        $table->string('admin_role', 20)->default('admin');
        $table->string('action', 120);
        $table->string('request_method', 10)->default('POST');
        $table->string('page')->default('');
        $table->string('target_type', 50)->default('');
        $table->unsignedBigInteger('target_id')->nullable();
        $table->string('ip_address', 64)->default('');
        $table->text('details')->default('');
        $table->timestamp('created_at')->useCurrent();
    });
}
$pwd = trim(stream_get_contents(STDIN));
$owner = Admin::query()->create(['username' => 'pilot_owner', 'password' => $pwd, 'role' => 'admin', 'status' => 'active']);
$member = Admin::query()->create(['username' => 'pilot_member', 'password' => $pwd, 'role' => 'admin', 'status' => 'active', 'project_scope_mode' => 'assigned']);
$projects = app(ProjectService::class);
$a = $projects->ensureDefaultProject();
$channel = DistributionChannel::query()->create(['name' => 'Pilot receiver', 'domain' => 'receiver.invalid', 'endpoint_url' => 'https://receiver.invalid', 'status' => 'active']);
if (getenv('GEOFLOW_TEST_RECEIVER_SECRET')) {
    $channel->update(['domain' => 'receiver.test', 'endpoint_url' => 'http://receiver.test:8787']);
    DistributionChannelSecret::query()->create(['distribution_channel_id' => $channel->id, 'key_id' => 'qa-agent',
        'status' => 'active', 'secret_ciphertext' => app(ApiKeyCrypto::class)->encrypt(getenv('GEOFLOW_TEST_RECEIVER_SECRET')),
        'scopes' => ['article.publish', 'health.check']]);
}
$channelIds = [$channel->id];
if (getenv('GEOFLOW_TEST_WP_PASSWORD')) {
    $wordpress = DistributionChannel::query()->create([
        'name' => 'WordPress sandbox', 'domain' => 'wordpress.test', 'endpoint_url' => 'http://wordpress.test',
        'channel_type' => 'wordpress_rest', 'channel_config' => ['wordpress_username' => 'pilot'], 'status' => 'active',
    ]);
    DistributionChannelSecret::query()->create([
        'distribution_channel_id' => $wordpress->id, 'key_id' => 'qa-wp', 'status' => 'active',
        'secret_ciphertext' => app(ApiKeyCrypto::class)->encrypt(getenv('GEOFLOW_TEST_WP_PASSWORD')),
        'scopes' => ['article.publish', 'health.check'],
    ]);
    $channelIds[] = $wordpress->id;
}
$projects->updateProject($owner, $a, ['name' => 'Project Alpha', 'channel_ids' => $channelIds]);
ProjectMember::query()->create(['project_id' => $a->id, 'admin_id' => $member->id, 'can_export_leads' => false]);
$b = $projects->createProject($owner, ['name' => 'Project Beta']);
for ($n = 2; $n < (int) getenv('GEOFLOW_TEST_LOAD_PROJECTS'); $n++) {
    $projects->createProject($owner, ['name' => 'Load '.$n]);
}
$library = TitleLibrary::query()->create(['name' => 'Pilot titles', 'title_count' => 2]);
foreach (['Fixture One', 'Fixture Two'] as $title) {
    Title::query()->create(['library_id' => $library->id, 'title' => $title, 'used_count' => 0, 'usage_count' => 0]);
}
$prompt = Prompt::query()->create(['name' => 'Content', 'type' => 'content', 'content' => 'Write {{title}}']);
$category = Category::query()->create(['name' => 'Demo', 'slug' => 'demo']);
$author = Author::query()->create(['name' => 'Writer']);
ChinaRegion::query()->firstOrCreate(['adcode' => '110100'], ['province_adcode' => '110000', 'level' => 2, 'region_kind' => 'city', 'name' => '北京', 'short_name' => '北京', 'province_short_name' => '北京', 'pinyin' => 'beijing', 'pinyin_short' => 'bj', 'default_slug' => 'beijing-test']);
$manager = app(CitySubsiteManagerService::class);
$config = $manager->getOrCreatePrimaryConfig($owner->id);
$config->forceFill(['enabled' => true, 'root_domain' => 'pilot.test', 'rollout_mode' => CitySubsiteConfig::ROLLOUT_IMMEDIATE])->save();
$manager->bindRegions($config, ['110100']);
$actors = [$owner, $member];
if (getenv('GEOFLOW_TEST_BATCH_A') === '1') {
    $form = LeadForm::query()->create(['name' => 'Contact', 'slug' => 'contact', 'status' => 'active', 'fields' => []]);
    foreach (range(1, 52) as $index) {
        LeadSubmission::query()->create(['lead_form_id' => $form->id, 'payload' => ['name' => 'Fixture '.$index], 'status' => 'new', 'note' => '=safe']);
    }
    if (getenv('GEOFLOW_TEST_RECEIVER_SECRET')) {
        DB::statement('insert into lead_submissions (lead_form_id,status,payload,note,created_at,updated_at)
            select lead_form_id,status,payload,note,created_at,updated_at
            from (select * from lead_submissions order by id limit 1) seed cross join generate_series(1,4950)');
        $external = DistributionChannel::query()->create(['name' => 'Other project', 'domain' => 'beta.invalid', 'endpoint_url' => 'https://beta.invalid', 'status' => 'active']);
        $projects->updateProject($owner, $b, ['name' => 'Project Beta', 'channel_ids' => [$external->id]]);
        $site = DB::table('hosted_site_profiles')->insertGetId(['distribution_channel_id' => $external->id, 'hostname' => 'beta.invalid', 'root_domain' => 'beta.invalid']);
        DB::table('lead_submissions')->insert(['hosted_site_profile_id' => $site, 'lead_form_id' => $form->id, 'payload' => '{}', 'status' => 'new', 'note' => 'outside-alpha']);
    }
    $topicLibrary = TitleLibrary::query()->create(['name' => 'Topic titles']);
    Title::query()->create(['library_id' => $topicLibrary->id, 'title' => 'GEO Guide', 'used_count' => 0]);
    foreach (['first', 'second'] as $key) {
        Article::query()->create(['title' => 'GEO '.$key, 'slug' => 'geo-'.$key, 'content' => 'GEO sourced content for '.$key, 'excerpt' => 'GEO facts for '.$key, 'status' => 'published', 'review_status' => 'approved', 'category_id' => $category->id, 'author_id' => $author->id, 'published_at' => now()]);
    }
    foreach (['super_admin', 'staff', 'client'] as $role) {
        $extra = Admin::query()->create(['username' => 'pilot_'.$role, 'role' => $role, 'password' => $pwd, 'status' => 'active']);
        if (! $extra->isSuperAdmin()) {
            $projects->addMember($owner, $a, $extra->id, $role === 'staff');
        }
        $actors[] = $extra;
    }
}
$fixtures = [];
foreach ($actors as $actor) {
    if ($actor->isClient()) {
        $fixtures[$actor->username] = ['actor' => $actor->id];

        continue;
    }
    $model = new AiModel(['name' => 'Pilot '.$actor->id, 'api_key' => app(ApiKeyCrypto::class)->encrypt('fixture'), 'model_id' => 'test', 'model_type' => 'chat', 'api_url' => 'https://model.invalid/v1', 'status' => 'active']);
    $model->forceFill(['owner_admin_id' => $actor->id, 'access_scope' => AiModel::ACCESS_SCOPE_USER_CONTENT])->save();
    $task = Task::query()->create(['name' => 'Alpha '.$actor->id, 'project_id' => $a->id, 'title_library_id' => $library->id, 'prompt_id' => $prompt->id, 'author_id' => $author->id, 'ai_model_id' => $model->id, 'status' => 'active', 'schedule_enabled' => 1, 'need_review' => 1, 'publish_interval' => 3600, 'article_limit' => 1, 'draft_limit' => 1, 'category_mode' => 'fixed', 'fixed_category_id' => $category->id, 'publish_scope' => 'local_only', 'model_selection_mode' => 'fixed', 'ai_quality_enabled' => false, 'next_publish_at' => now()->subMinute()]);
    if (getenv('GEOFLOW_TEST_RECEIVER_SECRET')) {
        $task->update(['publish_scope' => 'local_and_distribution', 'distribution_strategy' => 'broadcast']);
        app(DistributionOrchestrator::class)->syncTaskChannels($task, $channelIds);
    }
    $task->forceFill(app(AiExecutionContextFactory::class)->identityForTaskCreation($actor) ?? [])->save();
    $article = Article::query()->create(['title' => 'Approved article '.$actor->id, 'slug' => 'approved-'.$actor->id, 'content' => 'Verified fixture content.', 'category_id' => $category->id, 'author_id' => $author->id, 'project_id' => $a->id, 'task_id' => $task->id, 'status' => 'draft', 'review_status' => 'approved', 'publication_intent' => 'scheduled']);
    $fixtures[$actor->username] = ['actor' => $actor->id, 'task' => $task->id, 'article' => $article->id, 'form' => ['title_library_id' => $library->id, 'prompt_id' => $prompt->id, 'author_id' => $author->id, 'ai_model_id' => $model->id, 'status' => 'active', 'need_review' => 1, 'article_limit' => 1, 'draft_limit' => 1, 'category_mode' => 'fixed', 'fixed_category_id' => $category->id, 'publish_interval' => 60, 'model_selection_mode' => 'fixed']];
}
$other = $task->replicate()->fill(['project_id' => $b->id, 'status' => 'paused', 'name' => 'Beta restricted']);
$other->save();
if (getenv('GEOFLOW_TEST_BATCH_FINISH')) {
    foreach ($actors as $actor) {
        foreach (range(1, 3) as $index) {
            app(AiConversationRepository::class)->create($actor, $actor->username.' chat '.$index);
        }
        $fixtures[$actor->username]['device'] = $actor->createToken('device-'.$actor->username, ['browser-operations:read'], now()->addDay())->accessToken->id;
        if (! $actor->isClient()) {
            [$article,$model] = AccountOptimizationFixture::make($actor, $a->id);
            $fixtures[$actor->username] += ['target' => $article->id, 'model' => $model->id];
        }
    }
}
$intelligence = getenv('GEOFLOW_TEST_BATCH_C') === '1' ? AccountIntelligenceFixture::seed($actors) : [];
$distribution = getenv('GEOFLOW_TEST_BATCH_D') === '1' ? AccountDistributionFixture::seed($manager, $config, $channel) : [];
$site = getenv('GEOFLOW_TEST_BATCH_E') === '1' ? AccountSiteFixture::seed($a->id, $b->id) : [];
$governance = getenv('GEOFLOW_TEST_BATCH_F') === '1' ? AccountGovernanceFixture::seed() : [];
echo json_encode(['governance' => $governance, 'site' => $site, 'distribution' => $distribution, 'intelligence' => $intelligence, 'topic_library' => $topicLibrary->id ?? null, 'a' => $a->id, 'b' => $b->id, 'channel' => $channel->id, 'other' => $other->id, 'actors' => $fixtures], JSON_THROW_ON_ERROR).PHP_EOL;
