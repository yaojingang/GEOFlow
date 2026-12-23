<?php

namespace App\Http\Controllers\Admin;

use App\Data\Admin\ProjectScope;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Article;
use App\Models\ChinaRegion;
use App\Models\CitySubsite;
use App\Models\CitySubsiteArticle;
use App\Models\CitySubsiteConfig;
use App\Models\Topic;
use App\Models\TopicRevision;
use App\Services\Admin\ProjectScopedQueryService;
use App\Services\CitySubsites\ChinaRegionImportService;
use App\Services\CitySubsites\CitySubsiteAccess;
use App\Services\CitySubsites\CityTemplateVariableRenderer;
use App\Services\GeoFlow\ArticleAiQualityReleaseLedger;
use App\Services\Site\CitySubsiteResolver;
use App\Services\Topics\TopicPathService;
use App\Services\Topics\TopicPayload;
use App\Support\AdminWeb;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class SubsiteContentController extends Controller
{
    public function __construct(
        private readonly ChinaRegionImportService $regionImporter,
        private readonly CityTemplateVariableRenderer $renderer,
        private readonly CitySubsiteResolver $resolver,
        private readonly CitySubsiteAccess $access,
        private readonly ProjectScopedQueryService $scopedQuery,
        private readonly ArticleAiQualityReleaseLedger $releaseLedger,
    ) {}

    public function index(Request $request): View
    {
        $this->regionImporter->ensureSeeded();
        $admin = $this->authenticatedAdmin();
        $scope = $this->access->scopeFor($admin);

        $tab = in_array($request->query('tab'), ['articles', 'topics', 'intros'], true)
            ? (string) $request->query('tab')
            : 'articles';

        $provinceFilter = trim((string) $request->query('province', ''));
        $subsiteId = $request->integer('subsite_id');
        $statusFilter = trim((string) $request->query('status', ''));
        $search = trim((string) $request->query('search', ''));

        $provinces = ChinaRegion::query()
            ->enabled()
            ->where('level', ChinaRegion::LEVEL_PROVINCE)
            ->orderBy('sort_order')
            ->get(['adcode', 'name']);

        $activeSubsite = $subsiteId > 0
            ? $this->access->limitSubsites(CitySubsite::query(), $scope)->with('region')->find($subsiteId)
            : null;

        $subsiteOptions = $this->access->limitSubsites(CitySubsite::query(), $scope)
            ->with('region')
            ->when($provinceFilter !== '', fn ($q) => $q->whereHas('region', fn ($rq) => $rq->where('province_adcode', $provinceFilter)))
            ->orderBy('region_adcode')
            ->limit(150)
            ->get();

        $stats = [
            'articles' => $this->access->limitSubsiteArticles(CitySubsiteArticle::query(), $scope)->count(),
            'topics' => $this->cityTopics($scope)->count(),
            'intros_custom' => $this->access->limitSubsites(CitySubsite::query(), $scope)->where('intro_source', '!=', 'template')->count(),
            'subsites_total' => $this->access->limitSubsites(CitySubsite::query(), $scope)->count(),
        ];

        $viewData = [
            'pageTitle' => __('admin_pages.subsite_contents'),
            'activeMenu' => 'articles',
            'adminSiteName' => AdminWeb::siteName(),
            'tab' => $tab,
            'stats' => $stats,
            'provinces' => $provinces,
            'subsiteOptions' => $subsiteOptions,
            'activeSubsite' => $activeSubsite,
            'filters' => [
                'province' => $provinceFilter,
                'subsite_id' => $subsiteId,
                'status' => $statusFilter,
                'search' => $search,
            ],
            'articles' => null,
            'topics' => null,
            'intros' => null,
            'primaryArticles' => collect(),
            'primaryTopics' => collect(),
        ];

        if ($tab === 'articles') {
            $query = $this->access->limitSubsiteArticles(CitySubsiteArticle::query(), $scope)
                ->with(['subsite.region', 'article:id,title,slug,status,category_id', 'article.category:id,name', 'task:id,name']);

            if ($subsiteId > 0) {
                $query->where('city_subsite_id', $subsiteId);
            } elseif ($provinceFilter !== '') {
                $query->whereHas('subsite.region', fn ($q) => $q->where('province_adcode', $provinceFilter));
            }
            if (in_array($statusFilter, [CitySubsiteArticle::STATUS_PUBLISHED, CitySubsiteArticle::STATUS_DRAFT, CitySubsiteArticle::STATUS_HIDDEN], true)) {
                $query->where('status', $statusFilter);
            }
            if ($search !== '') {
                $like = '%'.mb_strtolower($search, 'UTF-8').'%';
                $query->where(function ($q) use ($like): void {
                    $q->whereRaw('LOWER(COALESCE(custom_title, \'\')) LIKE ?', [$like])
                        ->orWhereHas('article', fn ($aq) => $aq->whereRaw('LOWER(title) LIKE ?', [$like]))
                        ->orWhereHas('subsite.region', fn ($rq) => $rq->whereRaw('LOWER(name) LIKE ?', [$like]));
                });
            }

            $viewData['articles'] = $query->orderByDesc('published_at')->orderByDesc('id')->paginate(25)->withQueryString();
            $primaryArticles = Article::query();
            $this->scopedQuery->applyArticlesScope($primaryArticles, $scope);
            $viewData['primaryArticles'] = $primaryArticles
                ->published()
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->limit(50)
                ->get(['id', 'title']);
        } elseif ($tab === 'topics') {
            $query = $this->cityTopics($scope);
            if ($subsiteId > 0) {
                $query->where('site_key', 'city:'.$subsiteId);
            } elseif ($provinceFilter !== '') {
                $ids = CitySubsite::query()
                    ->whereHas('region', fn ($q) => $q->where('province_adcode', $provinceFilter))
                    ->pluck('id')
                    ->map(static fn ($id): string => 'city:'.$id)
                    ->all();
                $query->whereIn('site_key', $ids ?: ['__none__']);
            }
            if ($search !== '') {
                $like = '%'.mb_strtolower($search, 'UTF-8').'%';
                $query->whereRaw('LOWER(title) LIKE ?', [$like]);
            }

            $topics = $query->orderByDesc('id')->paginate(25)->withQueryString();
            $topicSubsiteIds = $topics->getCollection()
                ->map(static fn (Topic $t): int => (int) substr((string) $t->site_key, 5))
                ->filter(static fn (int $id): bool => $id > 0)
                ->unique()
                ->values()
                ->all();
            $viewData['topicSubsites'] = CitySubsite::query()->with('region')->whereIn('id', $topicSubsiteIds)->get()->keyBy('id');
            $viewData['topics'] = $topics;
            $viewData['primaryTopics'] = $scope->shouldFilterQueries() && ! $scope->includesPrimarySite
                ? collect()
                : Topic::query()
                    ->where('site_key', 'primary')
                    ->when($admin->isClient(), fn ($q) => $q->whereNotNull('public_revision_id'))
                    ->orderByDesc('id')
                    ->limit(50)
                    ->get(['id', 'title']);
        } else {
            $query = $this->access->limitSubsites(CitySubsite::query(), $scope)->with(['region', 'config']);
            if ($subsiteId > 0) {
                $query->whereKey($subsiteId);
            } elseif ($provinceFilter !== '') {
                $query->whereHas('region', fn ($q) => $q->where('province_adcode', $provinceFilter));
            }
            if (in_array($statusFilter, ['template', 'manual', 'ai_generated'], true)) {
                $query->where('intro_source', $statusFilter);
            }
            if ($search !== '') {
                $like = '%'.mb_strtolower($search, 'UTF-8').'%';
                $query->where(function ($q) use ($like): void {
                    $q->whereRaw('LOWER(hostname) LIKE ?', [$like])
                        ->orWhereHas('region', fn ($rq) => $rq->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(pinyin) LIKE ?', [$like]));
                });
            }

            $viewData['intros'] = $query->orderBy('region_adcode')->paginate(25)->withQueryString();
        }

        return view('admin.subsite-contents.index', $viewData);
    }

    public function editArticle(CitySubsiteArticle $item): View
    {
        $this->access->assertSubsiteArticles($this->authenticatedAdmin(), [(int) $item->id]);
        $item->load(['subsite.region', 'article.category']);

        return view('admin.subsite-contents.article-edit', [
            'pageTitle' => __('admin_pages.subsite_content_edit'),
            'activeMenu' => 'articles',
            'adminSiteName' => AdminWeb::siteName(),
            'item' => $item,
        ]);
    }

    public function updateArticle(Request $request, CitySubsiteArticle $item): RedirectResponse
    {
        $this->access->assertSubsiteArticles($this->authenticatedAdmin(), [(int) $item->id]);

        $data = $request->validate([
            'status' => ['required', 'in:published,draft,hidden'],
            'custom_title' => ['nullable', 'string', 'max:255'],
            'custom_excerpt' => ['nullable', 'string', 'max:2000'],
            'custom_content' => ['nullable', 'string', 'max:200000'],
            'custom_keywords' => ['nullable', 'string', 'max:500'],
            'custom_meta_description' => ['nullable', 'string', 'max:500'],
            'reset_overrides' => ['nullable', 'boolean'],
        ]);

        $saved = DB::transaction(function () use ($request, $data, $item): bool {
            if ($data['status'] === CitySubsiteArticle::STATUS_PUBLISHED && $this->releaseLedger->barsCitySubsiteDisplay($item)) {
                return false;
            }
            $this->saveArticleOverrides($request, $data, $item);

            return true;
        });
        if (! $saved) {
            return back()->withInput()->withErrors(__('article_quality_flow.errors.refused_forbidden'));
        }

        $this->recountSubsiteArticles((int) $item->city_subsite_id);

        return redirect()
            ->route('admin.subsite-contents.index', ['tab' => 'articles', 'subsite_id' => $item->city_subsite_id])
            ->with('message', '分站文章内容已保存（主站原文不受影响）。');
    }

    /** @param array<string, mixed> $data */
    private function saveArticleOverrides(Request $request, array $data, CitySubsiteArticle $item): void
    {
        if ($request->boolean('reset_overrides')) {
            $item->forceFill([
                'custom_title' => null,
                'custom_excerpt' => null,
                'custom_content' => null,
                'custom_keywords' => null,
                'custom_meta_description' => null,
                'title_localized_mode' => 'as_is',
                'status' => $data['status'],
            ])->save();
        } else {
            $item->forceFill([
                'status' => $data['status'],
                'custom_title' => filled($data['custom_title'] ?? null) ? trim((string) $data['custom_title']) : null,
                'custom_excerpt' => filled($data['custom_excerpt'] ?? null) ? trim((string) $data['custom_excerpt']) : null,
                'custom_content' => filled($data['custom_content'] ?? null) ? (string) $data['custom_content'] : null,
                'custom_keywords' => filled($data['custom_keywords'] ?? null) ? trim((string) $data['custom_keywords']) : null,
                'custom_meta_description' => filled($data['custom_meta_description'] ?? null) ? trim((string) $data['custom_meta_description']) : null,
                'title_localized_mode' => filled($data['custom_title'] ?? null) ? 'manual' : $item->title_localized_mode,
                'published_at' => $data['status'] === CitySubsiteArticle::STATUS_PUBLISHED ? ($item->published_at ?? now()) : $item->published_at,
            ])->save();
        }
    }

    public function batchArticles(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:publish,hide,delete,transfer'],
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => ['integer', 'min:1'],
            'target_subsite_id' => ['nullable', 'integer', 'exists:city_subsites,id'],
        ]);

        $items = CitySubsiteArticle::query()->whereIn('id', $data['item_ids'])->get();
        if ($items->isEmpty()) {
            return back()->withErrors('未找到选中的分站文章记录。');
        }
        $admin = $this->authenticatedAdmin();
        $this->access->assertSubsiteArticles($admin, $items->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all());
        if ($data['action'] === 'transfer' && ! empty($data['target_subsite_id'])) {
            $this->access->assertSubsite($admin, (int) $data['target_subsite_id']);
        }

        $affectedSubsiteIds = $items->pluck('city_subsite_id')->unique()->all();

        $saved = DB::transaction(function () use ($data, $items, &$affectedSubsiteIds): bool {
            if ($data['action'] === 'publish') {
                if ($items->sortBy('article_id')->contains(fn (CitySubsiteArticle $item): bool => $this->releaseLedger->barsCitySubsiteDisplay($item))) {
                    return false;
                }
                CitySubsiteArticle::query()->whereIn('id', $items->pluck('id'))->update([
                    'status' => CitySubsiteArticle::STATUS_PUBLISHED,
                    'published_at' => now(),
                ]);
            } elseif ($data['action'] === 'hide') {
                CitySubsiteArticle::query()->whereIn('id', $items->pluck('id'))->update([
                    'status' => CitySubsiteArticle::STATUS_HIDDEN,
                ]);
            } elseif ($data['action'] === 'delete') {
                CitySubsiteArticle::query()->whereIn('id', $items->pluck('id'))->delete();
            } elseif ($data['action'] === 'transfer' && ! empty($data['target_subsite_id'])) {
                $targetId = (int) $data['target_subsite_id'];
                $affectedSubsiteIds[] = $targetId;
                foreach ($items as $item) {
                    $duplicate = CitySubsiteArticle::withTrashed()
                        ->where('city_subsite_id', $targetId)
                        ->where('article_id', $item->article_id)
                        ->exists();
                    if (! $duplicate) {
                        $item->update(['city_subsite_id' => $targetId]);
                    }
                }
            }

            return true;
        });
        if (! $saved) {
            return back()->withErrors(__('article_quality_flow.errors.refused_forbidden'));
        }

        foreach (array_unique($affectedSubsiteIds) as $sid) {
            $this->recountSubsiteArticles((int) $sid);
        }

        return back()->with('message', sprintf('已完成对 %d 条分站文章的批量操作。', $items->count()));
    }

    public function manualAssignArticle(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'article_id' => ['required', 'integer', 'exists:articles,id'],
            'adcodes' => ['required', 'array', 'min:1'],
            'adcodes.*' => ['string', 'max:12'],
            'title_template' => ['nullable', 'string', 'max:255'],
        ]);

        $this->scopedQuery->assertArticlesAccessible($this->authenticatedAdmin(), [(int) $data['article_id']]);
        $article = Article::query()->findOrFail((int) $data['article_id']);
        $subsites = $this->resolveSubsitesByAdcodes($data['adcodes']);
        if ($subsites->isEmpty()) {
            return back()->withErrors('所选区域暂无已绑定的城市分站，请先在「分发管理 → 城市分站」绑定城市。');
        }

        $titleTemplate = trim((string) ($data['title_template'] ?? ''));
        $created = 0;

        $assigned = DB::transaction(function () use ($article, $subsites, $titleTemplate, &$created): bool {
            // 锁定后再检查，避免检查与分配之间正文被改成禁止发布的内容。
            if ($this->releaseLedger->barsDisplay(Article::query()->lockForUpdate()->findOrFail((int) $article->id))) {
                return false;
            }
            foreach ($subsites as $subsite) {
                $customTitle = null;
                if ($titleTemplate !== '') {
                    $vars = $this->renderer->variables($subsite, ['title' => (string) $article->title]);
                    $customTitle = $this->renderer->render($titleTemplate, $vars);
                }

                $record = CitySubsiteArticle::withTrashed()->firstOrNew([
                    'city_subsite_id' => (int) $subsite->id,
                    'article_id' => (int) $article->id,
                ]);
                if ($record->trashed()) {
                    $record->restore();
                }
                $record->fill([
                    'source_type' => CitySubsiteArticle::SOURCE_MANUAL,
                    'status' => CitySubsiteArticle::STATUS_PUBLISHED,
                    'custom_title' => $customTitle,
                    'title_localized_mode' => $customTitle !== null ? 'template_prefix' : 'as_is',
                    'published_at' => $record->published_at ?? now(),
                ])->save();
                $created++;
            }

            return true;
        });
        if (! $assigned) {
            return back()->withErrors(__('article_quality_flow.errors.refused_forbidden'));
        }

        foreach ($subsites as $subsite) {
            $this->recountSubsiteArticles((int) $subsite->id);
        }

        return back()->with('message', sprintf('已将文章《%s》分发至 %d 个城市分站。', $article->title, $created));
    }

    public function copyTopicToCities(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'source_topic_id' => ['required', 'integer', 'exists:topics,id'],
            'adcodes' => ['required', 'array', 'min:1'],
            'adcodes.*' => ['string', 'max:12'],
            'title_template' => ['nullable', 'string', 'max:255'],
            'publish_immediately' => ['nullable', 'boolean'],
        ]);

        $sourceTopic = Topic::query()->with('publicRevision')->findOrFail((int) $data['source_topic_id']);
        $this->access->assertTopicSource($this->authenticatedAdmin(), $sourceTopic);
        $subsites = $this->resolveSubsitesByAdcodes($data['adcodes']);
        if ($subsites->isEmpty()) {
            return back()->withErrors('所选区域暂无已绑定的城市分站。');
        }

        $titleTemplate = trim((string) ($data['title_template'] ?? '{city_short}{topic}'));
        $publishNow = $request->boolean('publish_immediately');
        $adminId = (int) auth('admin')->id();
        $created = 0;

        DB::transaction(function () use ($sourceTopic, $subsites, $titleTemplate, $publishNow, $adminId, &$created): void {
            foreach ($subsites as $subsite) {
                $vars = $this->renderer->variables($subsite, [
                    'topic' => (string) $sourceTopic->title,
                    'title' => (string) $sourceTopic->title,
                ]);
                $newTitle = $this->renderer->render($titleTemplate !== '' ? $titleTemplate : '{city_short}{topic}', $vars);
                $siteKey = $subsite->siteKey();
                $normalizedKey = TopicPayload::titleKey($newTitle);

                $exists = Topic::withTrashed()
                    ->where('site_key', $siteKey)
                    ->where('normalized_title_key', $normalizedKey)
                    ->exists();
                if ($exists) {
                    continue;
                }

                $draft = is_array($sourceTopic->draft_payload) ? $sourceTopic->draft_payload : [];
                $draft['title'] = $newTitle;
                if (! empty($draft['intro']) && is_string($draft['intro'])) {
                    $draft['intro'] = $this->renderer->render($draft['intro'], $vars);
                }
                $draft = app(TopicPayload::class)->normalize($draft);

                $slug = Str::slug($sourceTopic->slug.'-'.$subsite->slug);
                if ($slug === '' || Topic::withTrashed()->where('site_key', $siteKey)->where('slug', $slug)->exists()) {
                    $slug = 'topic-'.strtolower(Str::random(8));
                }

                $topic = Topic::query()->create([
                    'site_key' => $siteKey,
                    'slug' => $slug,
                    'title' => $newTitle,
                    'normalized_title_key' => $normalizedKey,
                    'owner_admin_id' => $adminId,
                    'draft_payload' => $draft,
                    'draft_version' => 1,
                ]);
                app(TopicPathService::class)->register($topic);

                if ($publishNow) {
                    $revision = TopicRevision::query()->create([
                        'topic_id' => $topic->id,
                        'path_generation' => (int) ($topic->path_generation ?? 1),
                        'number' => 1,
                        'draft_version' => 1,
                        'payload' => $draft,
                        'created_by_admin_id' => $adminId,
                    ]);
                    $topic->forceFill([
                        'public_revision_id' => $revision->id,
                        'published_by_admin_id' => $adminId,
                        'first_published_at' => now(),
                        'published_at' => now(),
                    ])->save();
                    $subsite->increment('topic_count');
                }

                $created++;
            }
        });

        return back()->with('message', sprintf('已成功为 %d 个城市分站生成专题页。', $created));
    }

    public function editIntro(CitySubsite $subsite): View
    {
        $this->access->assertSubsite($this->authenticatedAdmin(), (int) $subsite->id);
        $subsite->load(['region', 'region.province', 'config']);
        $config = $subsite->config;
        $template = $config?->resolvedCityIntroTemplate() ?? CitySubsiteConfig::defaultCityIntroTemplate();
        $vars = $this->renderer->variables($subsite, [
            'site_name' => (string) config('geoflow.site_name', config('app.name')),
        ]);

        return view('admin.subsite-contents.intro-edit', [
            'pageTitle' => ($subsite->region?->name ?? $subsite->slug).'城市介绍',
            'activeMenu' => 'articles',
            'adminSiteName' => AdminWeb::siteName(),
            'subsite' => $subsite,
            'defaultRendered' => [
                'title' => $this->renderer->render($template['title_template'], $vars),
                'summary' => $this->renderer->render($template['summary_template'], $vars),
                'body' => $this->renderer->render($template['body_template'], $vars),
            ],
        ]);
    }

    public function updateIntro(Request $request, CitySubsite $subsite): RedirectResponse
    {
        $this->access->assertSubsite($this->authenticatedAdmin(), (int) $subsite->id);

        $data = $request->validate([
            'intro_title' => ['nullable', 'string', 'max:200'],
            'intro_summary' => ['nullable', 'string', 'max:1000'],
            'intro_content' => ['nullable', 'string', 'max:30000'],
            'reset_default' => ['nullable', 'boolean'],
        ]);

        if ($request->boolean('reset_default')) {
            $subsite->forceFill([
                'intro_title' => null,
                'intro_summary' => null,
                'intro_content' => null,
                'intro_source' => 'template',
                'version' => (int) $subsite->version + 1,
            ])->save();
        } else {
            $subsite->forceFill([
                'intro_title' => filled($data['intro_title'] ?? null) ? trim((string) $data['intro_title']) : null,
                'intro_summary' => filled($data['intro_summary'] ?? null) ? trim((string) $data['intro_summary']) : null,
                'intro_content' => filled($data['intro_content'] ?? null) ? (string) $data['intro_content'] : null,
                'intro_source' => (filled($data['intro_title'] ?? null) || filled($data['intro_summary'] ?? null) || filled($data['intro_content'] ?? null)) ? 'manual' : 'template',
                'version' => (int) $subsite->version + 1,
            ])->save();
        }

        $this->resolver->invalidate($subsite->hostname);

        return redirect()
            ->route('admin.subsite-contents.index', ['tab' => 'intros'])
            ->with('message', '城市介绍已更新。');
    }

    /** @param list<string> $adcodes */
    private function resolveSubsitesByAdcodes(array $adcodes)
    {
        $codes = array_values(array_unique(array_filter(array_map('trim', $adcodes))));
        if ($codes === []) {
            return collect();
        }

        $regions = ChinaRegion::query()->whereIn('adcode', $codes)->get();
        $provCodes = $regions->where('level', ChinaRegion::LEVEL_PROVINCE)->pluck('adcode')->all();
        $cityCodes = $regions->where('level', ChinaRegion::LEVEL_CITY)->pluck('adcode')->all();
        $directCodes = $regions->whereIn('level', [ChinaRegion::LEVEL_CITY, ChinaRegion::LEVEL_DISTRICT])->pluck('adcode')->all();

        if ($directCodes === [] && $provCodes === [] && $cityCodes === []) {
            return collect();
        }

        return $this->access->limitSubsites(CitySubsite::query(), $this->access->scopeFor($this->authenticatedAdmin()))
            ->with(['region', 'config'])
            ->where(function ($q) use ($provCodes, $cityCodes, $directCodes): void {
                if ($directCodes !== []) {
                    $q->orWhereIn('region_adcode', $directCodes);
                }
                if ($provCodes !== []) {
                    $q->orWhereHas('region', fn ($rq) => $rq->whereIn('province_adcode', $provCodes));
                }
                if ($cityCodes !== []) {
                    $q->orWhereHas('region', fn ($rq) => $rq->whereIn('city_adcode', $cityCodes));
                }
            })
            ->get();
    }

    /** @return Builder<Topic> */
    private function cityTopics(ProjectScope $scope): Builder
    {
        return $this->access->limitCityTopics(Topic::query()->where('site_key', 'like', 'city:%'), $scope);
    }

    private function authenticatedAdmin(): Admin
    {
        $admin = auth('admin')->user();
        abort_unless($admin instanceof Admin, 403);

        return $admin;
    }

    private function recountSubsiteArticles(int $subsiteId): void
    {
        $count = CitySubsiteArticle::query()
            ->where('city_subsite_id', $subsiteId)
            ->where('status', CitySubsiteArticle::STATUS_PUBLISHED)
            ->whereNull('deleted_at')
            ->count();

        CitySubsite::query()->whereKey($subsiteId)->update([
            'article_count' => $count,
            'last_content_at' => now(),
        ]);
    }
}
