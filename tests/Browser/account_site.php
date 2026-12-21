<?php

use App\Contracts\Outbound\HostResolver;
use App\Jobs\IterateSiteThemeReplicationJob;
use App\Jobs\RunSiteThemeReplicationJob;
use App\Models\Admin;
use App\Models\AiModel;
use App\Models\AiSourceProvider;
use App\Models\AiVisibilityTopic;
use App\Models\Article;
use App\Models\ArticleDistribution;
use App\Models\DistributionChannel;
use App\Models\Keyword;
use App\Models\KeywordLibrary;
use App\Models\SiteSetting;
use App\Models\SiteThemeReplication;
use App\Models\UrlChangeRequest;
use App\Services\Admin\SiteThemePackageService;
use App\Services\Site\UrlChangeService;
use App\Support\Api\ContentCatalog;
use App\Support\Api\SiteCatalog;
use App\Support\GeoFlow\ApiKeyCrypto;
use App\Support\Site\FriendLinkSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\View;
use Tests\Support\FakeHostResolver;
use Tests\Support\ThemePackageFixture;

final class AccountSiteFixture
{
    public static function isolate(): void
    {
        app()->singleton(HostResolver::class, FakeHostResolver::class);
        config(['queue.connections.redis' => config('queue.connections.database')]);
        // Observe the KPI values passed to the real Web views before HTML formatting.
        View::composer(['admin.dashboard', 'admin.analytics.index', 'admin.analytics.content', 'admin.analytics.distribution', 'admin.analytics.leads', 'admin.analytics.traffic', 'admin.analytics.ai-visibility'], static function ($view): void {
            $path = match ($view->name()) {
                'admin.dashboard' => 'dashboardStats',
                'admin.analytics.index' => 'overview.metrics',
                'admin.analytics.content' => 'kpis',
                'admin.analytics.distribution','admin.analytics.leads' => 'summary.kpis',
                'admin.analytics.traffic' => 'logSummary.kpis',
                'admin.analytics.ai-visibility' => 'aiVisibilityOverview.kpis',
            };
            file_put_contents(storage_path('web-metrics.json'), json_encode([$path, data_get($view->getData(), $path)], JSON_THROW_ON_ERROR));
        });
        Http::preventStrayRequests();
        Http::fake([
            'https://example.com/*' => Http::response('<html><head><title>Reference</title></head><body><nav>Demo</nav><main><h1>Reference</h1><article>Sample article</article></main><footer>Footer</footer></body></html>'),
            'https://open.feedcoopapi.com/search_api/web_search' => Http::response(['LogId' => 'sample', 'Result' => ['WebResults' => []]]),
        ]);
    }

    public static function seed(int $a, int $b): array
    {
        $routes = [];
        foreach (ContentCatalog::definitions() as $op => $spec) {
            if (! isset(SiteCatalog::ROUTES[$spec['name']])) {
                continue;
            }
            $route = ContentCatalog::route($spec);
            $routes[substr($op, 8)] = [$spec['method'], '/'.$route->uri(), $route->parameterNames(), $route->gatherMiddleware()];
        }
        AiSourceProvider::query()->create([
            'name' => 'Doubao Search Custom',
            'provider_key' => AiSourceProvider::PROVIDER_DOUBAO_SEARCH_CUSTOM,
            'endpoint_url' => 'https://open.feedcoopapi.com/search_api/web_search',
            'api_key' => app(ApiKeyCrypto::class)->encrypt('test-search-key'),
            'status' => 'active',
            'daily_limit' => 0,
            'used_today' => 0,
            'total_used' => 0,
            'metadata_json' => [
                'count' => 10,
                'search_type' => 'web',
                'need_summary' => true,
                'need_content' => true,
                'need_url' => true,
                'content_formats' => 'Markdown',
                'sites' => [],
                'block_hosts' => [],
            ],
        ]);

        $deepSeekModel = AiModel::query()->create([
            'name' => 'DeepSeek Analysis',
            'version' => 'test',
            'api_key' => 'encrypted-deepseek-key',
            'model_id' => 'deepseek-v4-flash',
            'model_type' => 'chat',
            'api_url' => 'https://api.deepseek.com',
            'failover_priority' => 45,
            'daily_limit' => 0,
            'used_today' => 0,
            'total_used' => 0,
            'status' => 'active',
        ]);

        SiteSetting::query()->updateOrCreate(
            ['setting_key' => 'ai_visibility_deepseek_analysis_model_id'],
            ['setting_value' => (string) $deepSeekModel->id],
        );
        $model = $deepSeekModel->id;
        SiteSetting::updateOrCreate(['setting_key' => 'analytics_code'], ['setting_value' => '<script>OldTrackingTag()</script>']);
        $topic = AiVisibilityTopic::create(['name' => 'Pilot visibility'])->id;
        $library = KeywordLibrary::create(['name' => 'Pilot terms']);
        $keyword = Keyword::create(['library_id' => $library->id, 'keyword' => 'Pilot topic'])->id;
        $revision = app(FriendLinkSettings::class)->snapshot()['revision'];
        foreach ([$a => 'ScopeAlpha', $b => 'ScopeBeta'] as $project => $title) {
            Article::forceCreate(['category_id' => Article::firstOrFail()->category_id, 'author_id' => Article::firstOrFail()->author_id, 'title' => $title, 'slug' => strtolower($title), 'content' => 'Example report', 'status' => 'published', 'review_status' => 'approved', 'project_id' => $project, 'published_at' => now()]);
        }

        DB::table('view_logs')->insert(['article_id' => null, 'source' => 'local', 'method' => 'GET', 'path' => '/', 'route_name' => 'site.home', 'status_code' => 200, 'ip_address' => '192.0.2.1', 'user_agent' => 'Mozilla/5.0 Safari/537.36', 'created_at' => now()]);
        ArticleDistribution::create(['article_id' => Article::where('title', 'ScopeAlpha')->firstOrFail()->id, 'distribution_channel_id' => DistributionChannel::firstOrFail()->id, 'action' => 'publish', 'status' => 'failed', 'idempotency_key' => 'fixture-e']);

        return compact('routes', 'model', 'topic', 'keyword', 'revision');
    }

    public static function work(string $step): void
    {
        if ($step === 'change') {
            $change = UrlChangeRequest::firstOrFail();
            $service = app(UrlChangeService::class);
            for ($i = 0; $i < 30 && $change->refresh()->status === 'checking'; $i++) {
                $service->checkSegment($change);
            }
            if ($change->refresh()->status !== 'ready') {
                throw new RuntimeException($change->status);
            }
            echo $change->id;

        } elseif ($step === 'sample') {
            echo base64_encode(file_get_contents(ThemePackageFixture::archive(ThemePackageFixture::files())->getRealPath()));
        } elseif ($step === 'install') {
            $id = Admin::where('role', 'super_admin')->firstOrFail()->id;
            $service = app(SiteThemePackageService::class);
            $info = $service->inspect(ThemePackageFixture::archive(ThemePackageFixture::files()), $id);
            $service->install($id, $info['token'], true);
        } elseif ($step === 'generate') {
            $row = SiteThemeReplication::where('theme_id', 'pilot-design')->firstOrFail();
            $job = $row->status === 'iterating' ? new IterateSiteThemeReplicationJob($row->id, 'Larger spacing') : new RunSiteThemeReplicationJob($row->id);
            app()->call([$job, 'handle']);
            if ($row->refresh()->status !== 'ready') {
                throw new RuntimeException($row->status.' '.$row->error_message);
            }
        } elseif ($step === 'fail') {
            SiteThemeReplication::where('theme_id', 'pilot-copy')->firstOrFail()->forceFill(['status' => 'failed'])->save();
        } else {
            throw new LogicException($step);
        }
        if (in_array($step, ['fail', 'generate', 'install'], true)) {
            echo 'done';
        }
    }
}
