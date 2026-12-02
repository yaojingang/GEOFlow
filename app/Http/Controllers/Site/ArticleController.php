<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\Article;
use App\Models\CitySubsite;
use App\Models\CitySubsiteArticle;
use App\Services\CitySubsites\CityTemplateVariableRenderer;
use App\Services\Site\ArticlePermalinkService;
use App\Services\Site\LinkPoolRecommendationService;
use App\Services\Site\SiteScopedArticleQuery;
use App\Services\Site\SiteUrlGenerator;
use App\Services\Topics\TopicReadModel;
use App\Services\Topics\TopicSiteSettings;
use App\Support\Site\ArticleHtmlPresenter;
use App\Support\Site\ArticlePermalinkPolicy;
use App\Support\Site\ArticleStickyAdPicker;
use App\Support\Site\ArticleTextAdPicker;
use App\Support\Site\CurrentSite;
use App\Support\Site\SiteSettingsBag;
use App\Support\Site\SiteThemeViewResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 前台文章详情（对齐旧版 article.php：浏览计数、Markdown 正文、相关文章）。
 */
class ArticleController extends Controller
{
    public function __construct(
        private readonly SiteScopedArticleQuery $siteArticles,
        private readonly SiteUrlGenerator $urls,
        private readonly ArticlePermalinkService $articlePermalinks,
        private readonly LinkPoolRecommendationService $recommendations,
        private readonly CurrentSite $currentSite,
    ) {}

    public function resolve(Request $request): View|RedirectResponse
    {
        if (! in_array($request->method(), ['GET', 'HEAD'], true)) {
            throw new NotFoundHttpException(__('site.article_not_found'));
        }

        return $this->show($request);
    }

    public function show(Request $request): View|RedirectResponse
    {
        $requestPath = (string) parse_url($request->getRequestUri(), PHP_URL_PATH);
        $resolution = $this->articlePermalinks->resolve($requestPath);
        if ($resolution === null) {
            throw new NotFoundHttpException(__('site.article_not_found'));
        }
        $article = $resolution->article;
        $request->attributes->set('article_permalink.article_id', (int) $article->id);
        $request->attributes->set('article_permalink.source', $resolution->source);
        $request->attributes->set('article_permalink.reason', $resolution->reason);

        if (! $resolution->isCanonical) {
            $target = $this->urls->url($resolution->canonicalPath);
            $query = explode('?', $request->getRequestUri(), 2)[1] ?? '';
            if (preg_match('/[\x00-\x1F\x7F]/', $query) === 1) {
                throw new NotFoundHttpException(__('site.article_not_found'));
            }
            if (is_string($query) && $query !== '') {
                $target .= '?'.$query;
            }

            return redirect()->to($target, 301)->withHeaders([
                'Cache-Control' => 'public, max-age=3600, s-maxage=300',
            ]);
        }

        $map = SiteSettingsBag::all();
        $siteTitle = (string) ($map['site_name'] ?? config('geoflow.site_name', config('app.name')));
        $siteDescription = (string) ($map['site_description'] ?? config('geoflow.site_description', ''));
        $siteKeywords = (string) ($map['site_keywords'] ?? config('geoflow.site_keywords', ''));

        $citySubsiteMapping = null;
        if ($this->currentSite->isResolved() && $this->currentSite->isCitySubsite()) {
            $citySubsiteMapping = CitySubsiteArticle::query()
                ->where('city_subsite_id', (int) $this->currentSite->citySubsiteId())
                ->where('article_id', (int) $article->id)
                ->first();
            if ($citySubsiteMapping instanceof CitySubsiteArticle) {
                $citySubsiteMapping->applyOverridesToArticle($article);
            }
        }

        $rawContent = (string) $article->content;
        $body = ArticleHtmlPresenter::stripLeadingTitleHeading($rawContent, (string) $article->title);
        $excerpt = trim((string) $article->excerpt);
        if ($excerpt !== '') {
            $excerpt = ArticleHtmlPresenter::stripLeadingTitleHeading($excerpt, (string) $article->title);
        }

        $contentHtml = ArticleTextAdPicker::injectIntoContentHtml(
            ArticleHtmlPresenter::markdownToHtml($body)
        );
        $excerptPlain = $excerpt !== '' ? ArticleHtmlPresenter::cardSummary($article, 160) : '';

        $tags = $this->keywordTags((string) $article->keywords);

        $related = $this->siteArticles->query()
            ->with('category')
            ->where('category_id', $article->category_id)
            ->whereKeyNot($article->id)
            ->where(fn ($query) => $query->whereNull('articles.published_at')->orWhere('articles.published_at', '<=', now()))
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit(6)
            ->get(['id', 'title', 'slug', 'category_id', 'created_at', 'published_at']);

        $linkPoolDisabledForCity = false;
        if ($this->currentSite->isResolved() && $this->currentSite->isCitySubsite()) {
            $subsiteId = (int) $this->currentSite->citySubsiteId();
            $relatedIds = $related->pluck('id')->all();
            if ($relatedIds !== []) {
                $relatedOverrides = CitySubsiteArticle::query()
                    ->where('city_subsite_id', $subsiteId)
                    ->whereIn('article_id', $relatedIds)
                    ->get()
                    ->keyBy('article_id');
                foreach ($related as $relRow) {
                    if ($relRow instanceof Article && isset($relatedOverrides[$relRow->id])) {
                        $relatedOverrides[$relRow->id]->applyOverridesToArticle($relRow);
                    }
                }
            }
            $interlinkRules = $this->currentSite->citySubsite()?->config?->resolvedInterlinkRules() ?? [];
            $linkPoolDisabledForCity = ($interlinkRules['article_link_pool_scope'] ?? 'current_subsite') === 'disabled';
        }

        $recommendationBlock = null;
        if (! $linkPoolDisabledForCity) {
            try {
                $recommendationBlock = $this->recommendations->forArticle(
                    $article,
                    $related->pluck('id')->map(static fn ($id): int => (int) $id)->all(),
                );
            } catch (\Throwable $exception) {
                report($exception);
                $recommendationBlock = null;
            }
        }

        $pageTitle = (string) $article->title;
        $canonicalUrl = $this->urls->article($article);
        if ($this->currentSite->isResolved() && $this->currentSite->isCitySubsite()) {
            $citySubsite = $this->currentSite->citySubsite();
            if ($citySubsite instanceof CitySubsite && ! empty($map['city_seo_article_title_template'])) {
                $renderer = app(CityTemplateVariableRenderer::class);
                $primaryName = (string) (SiteSettingsBag::primaryAll()['site_name'] ?? config('geoflow.site_name', config('app.name')));
                $pageTitle = $renderer->renderTitle(
                    (string) $map['city_seo_article_title_template'],
                    $renderer->variables($citySubsite, [
                        'title' => (string) $article->title,
                        'site_name' => $primaryName,
                        'category' => (string) ($article->category?->name ?? ''),
                    ]),
                ) ?: $pageTitle;
            }
            if (($map['city_seo_canonical_mode'] ?? 'self') === 'primary'
                && (! $citySubsiteMapping instanceof CitySubsiteArticle || ! $citySubsiteMapping->hasOverrides())
                && $article->status === 'published') {
                $primaryBase = rtrim((string) config('geoflow.site_url', config('app.url')), '/');
                $primaryPolicy = ArticlePermalinkPolicy::fromRaw(SiteSettingsBag::primaryAll()[ArticlePermalinkPolicy::SETTING_KEY] ?? null);
                $canonicalUrl = $primaryBase.$this->articlePermalinks->path($article, $primaryPolicy);
            }
        }
        $pageDescription = filled($article->meta_description)
            ? trim((string) $article->meta_description)
            : ($excerptPlain !== '' ? $excerptPlain : ArticleHtmlPresenter::cardSummary($article, 160));
        $pageKeywords = implode(',', $tags);

        $stickyAd = ArticleStickyAdPicker::firstEnabled();

        $relatedTopics = app(TopicReadModel::class)->related(app(TopicSiteSettings::class)->currentKey(), (int) $article->id);

        return SiteThemeViewResolver::first('article', [
            'activeNav' => 'article',
            'article' => $article,
            'contentHtml' => $contentHtml,
            'excerptPlain' => $excerptPlain,
            'tags' => $tags,
            'relatedTopics' => $relatedTopics,
            'relatedArticles' => $related,
            'recommendationBlocks' => $recommendationBlock === null ? [] : [$recommendationBlock],
            'siteTitle' => $siteTitle,
            'siteDescription' => $siteDescription,
            'siteKeywords' => $siteKeywords,
            'pageTitle' => $pageTitle,
            'pageDescription' => $pageDescription,
            'pageKeywords' => $pageKeywords,
            'pageOgType' => 'article',
            'stickyAd' => $stickyAd,
            'canonicalUrl' => $canonicalUrl,
        ]);
    }

    /**
     * @return list<string>
     */
    private function keywordTags(string $keywords): array
    {
        $keywords = trim($keywords);
        if ($keywords === '') {
            return [];
        }

        $parts = preg_split('/[,，、\n]+/u', $keywords) ?: [];

        $out = [];
        foreach ($parts as $part) {
            $t = trim((string) $part);
            if ($t !== '' && ! in_array($t, $out, true)) {
                $out[] = $t;
            }
        }

        return array_slice($out, 0, 12);
    }
}
