<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\Article;
use App\Models\Category;
use App\Models\CitySubsite;
use App\Models\CitySubsiteArticle;
use App\Models\LeadForm;
use App\Services\CitySubsites\CityTemplateVariableRenderer;
use App\Services\Site\SiteScopedArticleQuery;
use App\Services\Site\SiteUrlGenerator;
use App\Services\Topics\TopicReadModel;
use App\Services\Topics\TopicSiteSettings;
use App\Support\Site\ArticleHtmlPresenter;
use App\Support\Site\CurrentSite;
use App\Support\Site\FriendLinkSettings;
use App\Support\Site\HomepageModuleBuilder;
use App\Support\Site\SiteSettingsBag;
use App\Support\Site\SiteThemeViewResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * 前台首页：最新列表、分类筛选、搜索；模板优先 {@see resources/views/theme/{themeId}/home.blade.php}，否则 {@see resources/views/site/home.blade.php}。
 */
class HomeController extends Controller
{
    public function __construct(
        private readonly SiteScopedArticleQuery $siteArticles,
        private readonly SiteUrlGenerator $urls,
        private readonly CurrentSite $currentSite,
        private readonly FriendLinkSettings $friendLinkSettings,
    ) {}

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('search', ''));
        $categoryId = max(0, (int) $request->query('category', 0));
        $page = max(1, (int) $request->query('page', 1));

        $map = SiteSettingsBag::all();
        $perPage = max(1, min(200, (int) ($map['per_page'] ?? config('geoflow.items_per_page', 12))));
        $featuredLimit = max(1, min(5, (int) ($map['featured_limit'] ?? 5)));

        $siteTitle = (string) ($map['site_name'] ?? config('geoflow.site_name', config('app.name')));
        $siteSubtitle = (string) ($map['site_subtitle'] ?? '');
        $siteDescription = (string) ($map['site_description'] ?? config('geoflow.site_description', ''));
        $siteKeywords = (string) ($map['site_keywords'] ?? config('geoflow.site_keywords', ''));
        $homepageCarouselSlides = $this->parseHomepageCarouselSlides((string) ($map['home_carousel_slides'] ?? '[]'));
        $homeTopics = $search === '' && $categoryId === 0 && $page === 1 ? app(TopicReadModel::class)->home(app(TopicSiteSettings::class)->currentKey()) : collect();
        $homepageModules = HomepageModuleBuilder::fromRaw((string) ($map['homepage_modules'] ?? '[]'));
        $homepageStyle = HomepageModuleBuilder::styleFromRaw((string) ($map['homepage_style'] ?? '{}'));
        $leadForms = Schema::hasTable('lead_forms')
            ? $this->allowedLeadForms(LeadForm::query(), $map)
                ->where('status', LeadForm::STATUS_ACTIVE)
                ->orderBy('name')
                ->get()
                ->keyBy('slug')
            : collect();

        $category = null;
        $categoryMissing = false;
        if ($categoryId > 0) {
            $category = Category::query()
                ->whereKey($categoryId)
                ->whereHas('articles', fn ($query) => $this->siteArticles->apply($query))
                ->first();
            $categoryMissing = ! $category instanceof Category;
        }

        $query = $this->siteArticles->query()->with(['category', 'author']);

        if ($search !== '') {
            $escaped = $this->escapeLike(mb_strtolower($search));
            $like = '%'.$escaped.'%';
            $query->where(function ($q) use ($like): void {
                $q->whereRaw('LOWER(title) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(excerpt, ?)) LIKE ?', ['', $like]);
            });
        } elseif ($category instanceof Category) {
            $query->where('category_id', $category->id);
        } elseif ($categoryMissing) {
            $query->whereRaw('1 = 0');
        }

        $articles = (clone $query)
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        if ($this->currentSite->isResolved() && $this->currentSite->isCitySubsite()) {
            $subsiteId = (int) $this->currentSite->citySubsiteId();
            $articleIds = $articles->getCollection()->pluck('id')->all();
            if ($articleIds !== []) {
                $overrides = CitySubsiteArticle::query()
                    ->where('city_subsite_id', $subsiteId)
                    ->whereIn('article_id', $articleIds)
                    ->get()
                    ->keyBy('article_id');
                foreach ($articles->getCollection() as $row) {
                    if ($row instanceof Article && isset($overrides[$row->id])) {
                        $overrides[$row->id]->applyOverridesToArticle($row);
                    }
                }
            }
        }

        $featuredArticles = collect();
        $hotArticles = collect();
        if ($search === '' && ! $category && $page === 1) {
            if (Schema::hasColumn('articles', 'is_featured')) {
                $featuredArticles = $this->siteArticles->query()
                    ->with(['category', 'author'])
                    ->where('is_featured', true)
                    ->orderByDesc('published_at')
                    ->orderByDesc('id')
                    ->limit($featuredLimit)
                    ->get();
            }

            if (Schema::hasColumn('articles', 'is_hot')) {
                $hotArticles = $this->siteArticles->query()
                    ->with(['category', 'author'])
                    ->where('is_hot', true)
                    ->orderByDesc('published_at')
                    ->orderByDesc('id')
                    ->limit(6)
                    ->get();
            }
        }

        $viewTitle = __('site.home_latest');
        if ($search !== '') {
            $viewTitle = __('site.search_breadcrumb', ['term' => $search]);
        } elseif ($category instanceof Category) {
            $viewTitle = $category->name;
        } elseif ($categoryMissing) {
            $viewTitle = __('site.category_not_found');
        } else {
            $viewTitle = __('site.home_latest');
        }

        $pageTitle = $search !== '' || $category instanceof Category
            ? $viewTitle.' - '.$siteTitle
            : ($siteSubtitle !== '' ? $siteSubtitle.' - '.$siteTitle : $siteTitle);
        if ($search === '' && ! $category && $this->currentSite->isResolved() && $this->currentSite->isCitySubsite()) {
            $citySubsite = $this->currentSite->citySubsite();
            if ($citySubsite instanceof CitySubsite && ! empty($map['city_seo_home_title_template'])) {
                $renderer = app(CityTemplateVariableRenderer::class);
                $primaryName = (string) (SiteSettingsBag::primaryAll()['site_name'] ?? config('geoflow.site_name', config('app.name')));
                $pageTitle = $renderer->renderTitle(
                    (string) $map['city_seo_home_title_template'],
                    $renderer->variables($citySubsite, [
                        'site_name' => $primaryName,
                        'site_subtitle' => $siteSubtitle,
                    ]),
                ) ?: $pageTitle;
            }
        }

        $pageDescription = $siteDescription;
        if ($search !== '') {
            $pageDescription = $search.' - '.$siteDescription;
        } elseif ($category instanceof Category && trim((string) $category->description) !== '') {
            $pageDescription = (string) $category->description;
        }

        $summaries = [];
        foreach ($articles as $row) {
            if ($row instanceof Article) {
                $summaries[$row->id] = ArticleHtmlPresenter::cardSummary($row, 120);
            }
        }
        foreach ($featuredArticles as $row) {
            if ($row instanceof Article && ! isset($summaries[$row->id])) {
                $summaries[$row->id] = ArticleHtmlPresenter::cardSummary($row, 120);
            }
        }
        foreach ($hotArticles as $row) {
            if ($row instanceof Article && ! isset($summaries[$row->id])) {
                $summaries[$row->id] = ArticleHtmlPresenter::cardSummary($row, 120);
            }
        }

        $canonicalUrl = $this->urls->home();
        if ($search !== '') {
            $canonicalUrl = $this->urls->home(['search' => $search]);
        } elseif ($category instanceof Category) {
            $canonicalUrl = $this->urls->category($category);
        } elseif ($categoryMissing) {
            $canonicalUrl = $this->urls->home(['category' => $categoryId]);
        }

        $showHomepageModules = $search === '' && ! $category && ! $categoryMissing && $page === 1;

        return SiteThemeViewResolver::first('home', [
            'activeNav' => 'home',
            'search' => $search,
            'category' => $category,
            'categoryMissing' => $categoryMissing,
            'categoryId' => $categoryId,
            'articles' => $articles,
            'featuredArticles' => $featuredArticles,
            'hotArticles' => $hotArticles,
            'cardSummaries' => $summaries,
            'siteTitle' => $siteTitle,
            'siteSubtitle' => $siteSubtitle,
            'siteDescription' => $siteDescription,
            'siteKeywords' => $siteKeywords,
            'homepageCarouselSlides' => $homepageCarouselSlides,
            'homeTopics' => $homeTopics,
            'homepageModules' => $homepageModules,
            'homepageStyle' => $homepageStyle,
            'leadForms' => $leadForms,
            'showHomepageModules' => $showHomepageModules,
            'friendLinks' => $showHomepageModules && $this->currentSite->isResolved() && $this->currentSite->isPrimary()
                ? $this->friendLinkSettings->visibleLinks() : [],
            'viewTitle' => $viewTitle,
            'pageTitle' => $pageTitle,
            'pageDescription' => $pageDescription,
            'pageKeywords' => $siteKeywords,
            'pageOgType' => 'website',
            'perPage' => $perPage,
            'canonicalUrl' => $canonicalUrl,
        ]);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function allowedLeadForms(Builder $query, array $map): Builder
    {
        if (! $this->currentSite->isHosted()) {
            return $query;
        }

        $slugs = json_decode((string) ($map['lead_form_slugs'] ?? '[]'), true);

        return $query->whereIn('slug', is_array($slugs) ? array_values(array_filter($slugs, 'is_string')) : []);
    }

    /**
     * @return array<int, array{image_url:string,title:string,link_url:string}>
     */
    private function parseHomepageCarouselSlides(string $raw): array
    {
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }

        $slides = [];
        foreach ($decoded as $item) {
            if (! is_array($item) || empty($item['enabled'])) {
                continue;
            }

            $imageUrl = trim((string) ($item['image_url'] ?? ''));
            if ($imageUrl === '') {
                continue;
            }

            $slides[] = [
                'image_url' => $imageUrl,
                'title' => trim((string) ($item['title'] ?? '')),
                'link_url' => trim((string) ($item['link_url'] ?? '')),
            ];

            if (count($slides) >= 3) {
                break;
            }
        }

        return $slides;
    }
}
