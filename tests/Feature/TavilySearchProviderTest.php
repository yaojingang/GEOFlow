<?php

namespace Tests\Feature;

use App\Data\Ai\SystemAiIdentity;
use App\Models\Admin;
use App\Models\AiSourceProvider;
use App\Models\AiVisibilityRun;
use App\Services\Admin\AdminAiSourceProviderService;
use App\Services\GeoFlow\AiVisibility\AiVisibilityConfigurationResolver;
use App\Services\GeoFlow\AiVisibility\AiVisibilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TavilySearchProviderTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_tavily_provider_and_enforces_endpoint_allowlist(): void
    {
        $admin = $this->createSuperAdmin();
        $service = app(AdminAiSourceProviderService::class);

        $provider = $service->createProvider($admin, [
            'provider_key' => AiSourceProvider::PROVIDER_TAVILY_SEARCH,
            'name' => 'Tavily 搜索',
            'endpoint_url' => '',
            'api_key' => 'tvly-test-key',
            'count' => 5,
            'sites' => "example.com\ntrusted.example",
            'block_hosts' => 'blocked.example',
        ]);

        $this->assertSame(AiSourceProvider::PROVIDER_TAVILY_SEARCH, $provider->provider_key);
        $this->assertSame(
            (string) config('geoflow.ai_visibility.tavily_search_endpoint'),
            (string) $provider->endpoint_url,
        );
        $options = $provider->visibilitySearchOptions();
        $this->assertSame(5, $options['count']);
        $this->assertSame(['example.com', 'trusted.example'], $options['sites']);
        $this->assertSame(['blocked.example'], $options['block_hosts']);

        $this->expectException(ValidationException::class);
        $service->createProvider($admin, [
            'provider_key' => AiSourceProvider::PROVIDER_TAVILY_SEARCH,
            'name' => 'Tavily 非法端点',
            'endpoint_url' => 'https://evil.example.com/search',
            'api_key' => 'tvly-test-key',
        ]);
    }

    public function test_it_rejects_doubao_endpoint_for_tavily_provider(): void
    {
        $admin = $this->createSuperAdmin();
        $service = app(AdminAiSourceProviderService::class);

        $this->expectException(ValidationException::class);
        $service->createProvider($admin, [
            'provider_key' => AiSourceProvider::PROVIDER_TAVILY_SEARCH,
            'name' => 'Tavily 误配豆包端点',
            'endpoint_url' => 'https://open.feedcoopapi.com/search_api/web_search',
            'api_key' => 'tvly-test-key',
        ]);
    }

    public function test_it_runs_tavily_search_and_persists_sources(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.tavily.com/search' => Http::response([
                'query' => 'GEOFlow',
                'results' => [
                    [
                        'title' => 'GEOFlow 官网',
                        'url' => 'https://www.example.com/geoflow',
                        'content' => 'GEOFlow 帮助内容进入 AI 回答。',
                        'score' => 0.92,
                        'raw_content' => '# GEOFlow 完整正文',
                        'published_date' => '2026-01-01T00:00:00Z',
                    ],
                    [
                        'title' => '第二条结果',
                        'url' => 'https://www.example.org/second',
                        'content' => '第二条内容摘要。',
                        'score' => 0.31,
                    ],
                ],
                'response_time' => 0.42,
                'request_id' => 'req_tavily_1',
            ]),
        ]);

        $admin = $this->createSuperAdmin();
        $provider = app(AdminAiSourceProviderService::class)->createProvider($admin, [
            'provider_key' => AiSourceProvider::PROVIDER_TAVILY_SEARCH,
            'name' => 'Tavily 搜索',
            'api_key' => 'tvly-test-key',
            'count' => 2,
            'sites' => 'example.com',
            'block_hosts' => 'blocked.example',
        ]);

        $resolver = app(AiVisibilityConfigurationResolver::class);
        $this->assertSame(
            $provider->getKey(),
            (int) $resolver->searchProvider(SystemAiIdentity::visibilityCollection())?->getKey(),
        );

        $run = app(AiVisibilityService::class)->runSearchProvider($provider, 'GEOFlow AI 可见性');

        $this->assertSame(AiVisibilityRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(AiVisibilityRun::PROVIDER_TAVILY_SEARCH, $run->provider_type);
        $this->assertSame(AiSourceProvider::PROVIDER_TAVILY_SEARCH, $run->provider_key);
        $this->assertSame(1, (int) $provider->fresh()->used_today);
        $this->assertSame(2, $run->sources()->count());
        $this->assertDatabaseHas('ai_visibility_sources', [
            'ai_visibility_run_id' => (int) $run->id,
            'title' => 'GEOFlow 官网',
            'domain' => 'example.com',
        ]);

        Http::assertSent(function ($request): bool {
            $payload = $request->data();

            return $request->url() === 'https://api.tavily.com/search'
                && $request->hasHeader('Authorization', 'Bearer tvly-test-key')
                && ($payload['query'] ?? null) === 'GEOFlow AI 可见性'
                && ($payload['max_results'] ?? null) === 2
                && ($payload['topic'] ?? null) === 'general'
                && ($payload['include_domains'] ?? null) === ['example.com']
                && ($payload['exclude_domains'] ?? null) === ['blocked.example'];
        });
    }

    public function test_it_falls_back_to_doubao_provider_key_for_unknown_values(): void
    {
        $admin = $this->createSuperAdmin();

        $provider = app(AdminAiSourceProviderService::class)->createProvider($admin, [
            'provider_key' => 'unknown_provider',
            'name' => '未知供应商回落豆包',
            'api_key' => 'test-search-key',
        ]);

        $this->assertSame(AiSourceProvider::PROVIDER_DOUBAO_SEARCH_CUSTOM, $provider->provider_key);
    }

    private function createSuperAdmin(): Admin
    {
        return Admin::query()->create([
            'username' => 'tavily-owner-'.uniqid(),
            'display_name' => 'Tavily Owner',
            'password' => 'secret',
            'role' => 'super_admin',
            'status' => 'active',
            'ai_config_access_version' => 1,
        ]);
    }
}
