<?php

namespace App\Services\CitySubsites {
    // Keep both randomized wildcard probes local in the disposable HTTP server.
    function dns_get_record(string $hostname, int $type): array
    {
        return [['type' => 'A', 'ip' => '192.0.2.10']];
    }
}

namespace {
    use App\Contracts\Outbound\HostResolver;
    use App\Models\Admin;
    use App\Models\Article;
    use App\Models\ArticleDistribution;
    use App\Models\ChinaRegion;
    use App\Models\CitySubsite;
    use App\Models\CitySubsiteArticle;
    use App\Models\CitySubsiteConfig;
    use App\Models\DistributionChannel;
    use App\Models\LinkPoolThemeAdaptation;
    use App\Models\SiteSetting;
    use App\Models\SiteThemeBinding;
    use App\Models\Task;
    use App\Models\UrlChangeRequest;
    use App\Services\Api\ThemeRevisionStorage;
    use App\Services\CitySubsites\CitySubsiteManagerService;
    use App\Services\LinkPool\LinkCampaignService;
    use App\Services\LinkPool\LinkPoolThemeAdaptationService;
    use App\Services\Site\UrlChangeService;
    use App\Services\Topics\TopicService;
    use App\Support\Api\ContentCatalog;
    use App\Support\Api\DistributionCatalog;
    use App\Support\Site\HomepageModuleBuilder;
    use App\Support\Site\SiteThemeCatalog;
    use Illuminate\Support\Facades\Http;
    use Illuminate\Support\Str;
    use Tests\Support\FakeHostResolver;

    final class AccountDistributionFixture
    {
        public static function isolate(): void
        {
            Http::preventStrayRequests();
            Http::fake(['*' => Http::response(['ok' => true, 'success' => true, 'capability_version' => '1.2', 'package_version' => 'fixture', 'active_theme' => 'default', 'front_mode' => 'static', 'supported_modules' => HomepageModuleBuilder::TYPES, 'supported_routes' => ['/'], 'supports_homepage_style' => true, 'supports_home_carousel_slides' => true, 'supports_article_text_ads' => true, 'supports_static_generation' => true])]);
            app()->singleton(HostResolver::class, FakeHostResolver::class);
            config(['queue.connections.redis' => config('queue.connections.database'), 'geoflow.hosted_sites.enabled' => true, 'geoflow.hosted_sites.root_domains' => ['sites.test'], 'geoflow.hosted_sites.network_preflight_enabled' => false, 'geoflow.link_pool_theme_shared_storage' => true]);
            if (file_exists(storage_path('distribution-theme'))) {
                config(['geoflow.default_theme' => 'adaptation-fixture', 'cache.default' => 'array']);
                self::catalog();
            }
        }

        public static function seed(CitySubsiteManagerService $manager, CitySubsiteConfig $config, DistributionChannel $channel): array
        {
            $routes = [];
            foreach (ContentCatalog::definitions() as $op => $spec) {
                if (! isset(DistributionCatalog::ROUTES[$spec['name']])) {
                    continue;
                }
                $route = ContentCatalog::route($spec);
                $routes[substr($op, 8)] = [$spec['method'], '/'.$route->uri(), $route->parameterNames(), $route->gatherMiddleware()];
            }
            foreach (['310100' => 'shanghai', '320100' => 'nanjing', '330100' => 'hangzhou'] as $code => $slug) {
                ChinaRegion::query()->firstOrCreate(['adcode' => (string) $code], ['province_adcode' => substr($code, 0, 2).'0000', 'level' => 2, 'region_kind' => 'city', 'name' => $slug, 'short_name' => $slug, 'province_short_name' => $slug, 'pinyin' => $slug, 'pinyin_short' => $slug, 'default_slug' => $slug]);
            }
            $manager->bindRegions($config, ['310100']);
            $city = CitySubsite::where('region_adcode', '110100')->firstOrFail()->id;
            $other = CitySubsite::where('region_adcode', '310100')->firstOrFail()->id;
            $articles = Article::whereIn('slug', ['geo-first', 'geo-second'])->orderBy('id')->get();
            $article = $articles->first()->id;
            $item = CitySubsiteArticle::create(['city_subsite_id' => $city, 'article_id' => $article, 'custom_title' => 'CityProof', 'custom_content' => 'PrivateBody'])->id;
            $admin = Admin::where('role', 'super_admin')->firstOrFail();
            $topics = app(TopicService::class);
            $record = $topics->create('primary', ['title' => 'GuideD', 'intro' => 'Visible', 'template_key' => 'default', 'articles' => $articles->map(fn ($a) => ['article_id' => $a->id, 'reason' => 'Source', 'group' => 'Guide'])->all()], $admin->id);
            $topics->publish($record, 1, $admin->id);
            $topic = $record->id;
            $job = ArticleDistribution::create(['article_id' => $article, 'distribution_channel_id' => $channel->id, 'status' => 'failed', 'action' => 'publish', 'idempotency_key' => Str::uuid(), 'remote_id' => 'fixture', 'remote_url' => 'https://receiver.invalid/post'])->id;
            $sample = (string) Str::uuid();
            LinkPoolThemeAdaptation::create(['id' => $sample, 'site_key' => 'primary', 'theme_id' => 'default', 'admin_id' => $admin->id, 'status' => 'failed', 'phase' => 'failed']);
            $campaign = app(LinkCampaignService::class)->saveDraft(null, ['source_site_key' => 'primary', 'name' => 'DraftD', 'mode' => 'related', 'priority' => 10, 'limit' => 4, 'scope' => 'all', 'target_ids' => [], 'base_revision' => 0], $admin->id);

            return compact('campaign', 'sample', 'routes', 'city', 'other', 'article', 'item', 'topic', 'job');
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
                echo json_encode(['change_id' => $change->id, 'credential' => $service->credential($change), 'confirmation' => $service->phrase($change)], JSON_THROW_ON_ERROR);
            } elseif ($step === 'bind') {
                $channel = DistributionChannel::where('channel_type', 'hosted_site')->firstOrFail();
                $task = Task::where('name', 'Alpha '.Admin::where('role', 'super_admin')->firstOrFail()->id)->firstOrFail();
                $task->forceFill(['publish_scope' => 'distribution_only'])->save();
                Article::where('task_id', $task->id)->update(['status' => 'private', 'publication_intent' => 'none']);
                $task->distributionChannels()->sync([$channel->id]);
            } elseif ($step === 'theme') {
                touch(storage_path('distribution-theme'));
                self::catalog();
                self::theme();
            } elseif ($step === 'run') {
                $task = LinkPoolThemeAdaptation::where('status', 'queued')->firstOrFail();
                app(LinkPoolThemeAdaptationService::class)->run($task->id);
                if ($task->refresh()->status !== 'completed') {
                    throw new RuntimeException($task->error_message ?? $task->status);
                }
            } elseif ($step === 'reset') {
                @unlink(storage_path('distribution-theme'));
            }
        }

        private static function catalog(): void
        {
            app()->instance(SiteThemeCatalog::class, new class extends SiteThemeCatalog
            {
                public function all(): array
                {
                    return [['id' => 'adaptation-fixture', 'source' => 'builtin', 'name' => 'Fixture', 'version' => '1', 'description' => ''], ['id' => 'default', 'source' => 'builtin', 'name' => 'Default', 'version' => '1', 'description' => '']];
                }
            });
        }

        private static function theme(): void
        {
            $themeId = 'adaptation-fixture';
            $siteKey = 'primary';
            if ($siteKey === 'primary') {
                SiteSetting::query()->updateOrCreate(['setting_key' => 'active_theme'], ['setting_value' => $themeId]);
                SiteSetting::query()->updateOrCreate(['setting_key' => 'article_recommendations'], ['setting_value' => json_encode(['enabled' => false, 'revision' => 0])]);
            }
            $source = <<<'BLADE'
@extends('theme.__THEME__.layout')
@section('content')
<article>{{ $article->title }}</article>
@if($relatedArticles->isNotEmpty())
    <section><h2>相关文章</h2></section>
@endif
@endsection
BLADE;
            $source = str_replace('__THEME__', $themeId, $source);
            $base = app(ThemeRevisionStorage::class)->create((string) Str::uuid(), $themeId, [
                'resources/views/theme/'.$themeId.'/article.blade.php' => $source,
                'resources/views/theme/'.$themeId.'/layout.blade.php' => '<html><head><link rel="stylesheet" href="{{ asset(\'themes/'.$themeId.'/theme.css\') }}">@stack("head")</head><body>@yield("content")@stack("scripts")</body></html>',
                'resources/views/theme/'.$themeId.'/home.blade.php' => '<html><body><h1>Fixture home</h1></body></html>',
                'resources/views/site/partials/link-pool.blade.php' => (string) file_get_contents(resource_path('views/site/partials/link-pool.blade.php')),
                'public/themes/'.$themeId.'/theme.css' => 'article { color: #111827; }',
            ], []);
            SiteThemeBinding::query()->create(['site_key' => $siteKey, 'theme_id' => $themeId, 'revision_id' => $base->id, 'settings' => [], 'lock_version' => 0]);

        }
    }
}
