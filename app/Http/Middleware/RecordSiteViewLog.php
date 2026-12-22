<?php

namespace App\Http\Middleware;

use App\Services\Site\SiteScopedArticleQuery;
use App\Services\SystemUpdater\RecoveryState;
use App\Support\Site\CurrentSite;
use App\Support\Site\SiteThemePreviewContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * 前台访问日志：为数据分析模块保存 PV、路径、来源和爬虫识别所需的 User-Agent。
 */
class RecordSiteViewLog
{
    public function __construct(
        private readonly CurrentSite $currentSite,
        private readonly SiteScopedArticleQuery $siteArticles,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->attributes->get('link_pool.theme_readback') === true || strtoupper((string) $request->method()) !== 'GET') {
            return $response;
        }

        $state = app(RecoveryState::class)->snapshot();
        if ($state !== null && $state['phase'] !== 'ready') {
            return $response;
        }

        $this->recordCanonicalArticleRead($request, $response);

        if (! Schema::hasTable('view_logs')) {
            return $response;
        }

        try {
            $row = [
                'article_id' => $this->resolveArticleId($request, $response),
                'hosted_site_profile_id' => $this->currentSite->profileId(),
                'source' => $this->currentSite->isHosted()
                    ? 'hosted_site'
                    : ($this->currentSite->isCitySubsite() ? 'city_subsite' : 'local'),
                'method' => strtoupper((string) $request->method()),
                'path' => $this->path($request),
                'route_name' => $request->route()?->getName(),
                'status_code' => $response->getStatusCode(),
                'ip_address' => (string) ($request->ip() ?? ''),
                'user_agent' => $this->limit($request->userAgent(), 1024),
                'referer' => $this->limit($request->headers->get('referer'), 2048),
                'created_at' => now(),
            ];
            if (Schema::hasColumn('view_logs', 'city_subsite_id')) {
                $row['city_subsite_id'] = $this->currentSite->citySubsiteId();
            }
            DB::table('view_logs')->insert($row);
        } catch (\Throwable) {
            // 日志写入不能影响前台访问。
        }

        return $response;
    }

    private function recordCanonicalArticleRead(Request $request, Response $response): void
    {
        $articleId = $request->attributes->get('article_permalink.article_id');
        if ($response->getStatusCode() !== 200
            || ! is_numeric($articleId)
            || app(SiteThemePreviewContext::class)->isActive()) {
            return;
        }

        try {
            $this->siteArticles->query()->whereKey((int) $articleId)->toBase()->increment('view_count');
        } catch (\Throwable) {
            // 阅读计数不能影响已经成功生成的页面响应。
        }
    }

    private function resolveArticleId(Request $request, Response $response): ?int
    {
        $resolvedArticleId = $request->attributes->get('article_permalink.article_id');
        if ($response->getStatusCode() < 400 && is_numeric($resolvedArticleId)) {
            return (int) $resolvedArticleId;
        }

        if ($response->getStatusCode() >= 400 || $request->route()?->getName() !== 'site.article') {
            return null;
        }

        $slug = trim((string) $request->route('slug', ''));
        if ($slug === '') {
            return null;
        }

        $articleId = $this->siteArticles->query()
            ->where('slug', $slug)
            ->value('id');

        return $articleId !== null ? (int) $articleId : null;
    }

    private function path(Request $request): string
    {
        $path = '/'.trim((string) $request->path(), '/');

        return $path === '/' ? '/' : $this->limit($path, 2048);
    }

    private function limit(?string $value, int $limit): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_substr($value, 0, $limit);
    }
}
