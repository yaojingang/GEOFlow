<?php

namespace App\Support\Api;

use App\Models\Admin;
use Illuminate\Routing\Route;

final class ContentCatalog
{
    /** Reviewed named actions only. A trailing ! requires protected workflow access. */
    public const ROUTES = [
        'articles.ai-quality.override' => ['POST', 'ArticleController@overrideAiQuality', 'articles.manage', 'articles.quality.override'],
        'articles.ai-quality.recheck' => ['POST', 'ArticleController@recheckAiQuality', 'articles.manage', 'articles.quality.recheck'],
        'articles.ai-quality.status' => ['GET', 'ArticleController@aiQualityStatus', 'articles.manage', 'articles.quality.status'],
        'articles.ai-quality.workflow-retry' => ['POST', 'ArticleController@retryAiQualityWorkflow', 'articles.manage', 'articles.quality.retry'],
        'articles.batch.delete' => ['POST', 'ArticleController@batchDelete', 'articles.manage', 'articles.batch.trash'],
        'articles.batch.export-markdown.download' => ['GET', 'ArticleController@downloadMarkdownExport', 'articles.manage', 'articles.exports.download'],
        'articles.batch.export-markdown.prepare' => ['POST', 'ArticleController@prepareMarkdownExport', 'articles.manage', 'articles.exports.create'],
        'articles.batch.force-delete' => ['POST', 'ArticleController@batchForceDelete', 'articles.manage', 'articles.batch.force-delete'],
        'articles.batch.restore' => ['POST', 'ArticleController@batchRestore', 'articles.manage', 'articles.batch.restore'],
        'articles.batch.update-review' => ['POST', 'ArticleController@batchUpdateReview', 'articles.manage', 'articles.batch.review'],
        'articles.batch.update-status' => ['POST', 'ArticleController@batchUpdateStatus', 'articles.manage', 'articles.batch.status'],
        'articles.create' => ['GET', 'ArticleController@create', 'articles.manage', 'articles.create-schema'],
        'articles.edit' => ['GET', 'ArticleController@edit', 'articles.manage', 'articles.show articles.edit-schema'],
        'articles.editor.generate' => ['POST', 'ArticleEditorAssistantController@generate', 'articles.manage', 'articles.editor.generate'],
        'articles.editor.images.upload' => ['POST', 'ArticleEditorAssetController@uploadImage', 'articles.manage', 'articles.editor.images.upload'],
        'articles.editor.titles' => ['GET', 'ArticleEditorAssistantController@titles', 'articles.manage', 'articles.editor.titles'],
        'articles.editor.wechat-html' => ['POST', 'ArticleEditorAssetController@exportWeChatHtml', 'articles.manage', 'articles.editor.wechat-export'],
        'articles.force-delete' => ['POST', 'ArticleController@forceDelete', 'articles.manage', 'articles.force-delete'],
        'articles.index' => ['GET', 'ArticleController@index', 'articles.view', 'articles.list'],
        'articles.restore' => ['POST', 'ArticleController@restore', 'articles.manage', 'articles.restore'],
        'articles.risk-scan' => ['POST', 'ArticleController@recheckRisk', 'articles.manage', 'articles.risk-scan'],
        'articles.store' => ['POST', 'ArticleController@store', 'articles.manage', 'articles.create'],
        'articles.trash.empty' => ['POST', 'ArticleController@emptyTrash', 'articles.manage', 'articles.trash.empty'],
        'articles.update' => ['PUT', 'ArticleController@update', 'articles.manage', 'articles.update'],
        'topics.action' => ['POST', 'TopicController@action', 'topics.manage', 'topics.publish topics.approve topics.withdraw topics.trash topics.restore'],
        'topics.articles' => ['GET', 'TopicController@articles', 'topics.manage', 'topics.source-articles.list'],
        'topics.batches.action' => ['POST', 'TopicBatchController@action', 'topics.manage', 'topic-batches.cancel topic-batches.retry topic-batches.continue'],
        'topics.batches.create' => ['GET', 'TopicBatchController@create', 'topics.manage', 'topic-batches.create-schema'],
        'topics.batches.preview' => ['POST', 'TopicBatchController@preview', 'topics.manage', 'topic-batches.preview'],
        'topics.batches.show' => ['GET', 'TopicBatchController@show', 'topics.manage', 'topic-batches.show'],
        'topics.batches.status' => ['GET', 'TopicBatchController@status', 'topics.manage', 'topic-batches.status'],
        'topics.batches.store' => ['POST', 'TopicBatchController@store', 'topics.manage', 'topic-batches.create'],
        'topics.bulk' => ['POST', 'TopicController@bulk', 'topics.manage', 'topics.batch.publish topics.batch.withdraw topics.batch.trash topics.batch.generate topics.batch.retry-generation'],
        'topics.create' => ['GET', 'TopicController@create', 'topics.manage', 'topics.create-schema'],
        'topics.edit' => ['GET', 'TopicController@edit', 'topics.manage', 'topics.show topics.edit-schema'],
        'topics.history' => ['GET', 'TopicController@history', 'topics.manage', 'topics.revisions.list'],
        'topics.index' => ['GET', 'TopicController@index', 'topics.view', 'topics.list'],
        'topics.paths.confirm' => ['POST', 'TopicPathController@confirm', 'topics.manage', 'topics.paths.confirm'],
        'topics.paths.edit' => ['GET', 'TopicPathController@edit', 'topics.manage', 'topics.paths.show'],
        'topics.paths.preview' => ['POST', 'TopicPathController@preview', 'topics.manage', 'topics.paths.preview'],
        'topics.preview' => ['GET', 'TopicController@preview', 'topics.view', 'topics.preview'],
        'topics.revisions.preview' => ['GET', 'TopicController@revision', 'topics.manage', 'topics.revisions.show'],
        'topics.revisions.restore' => ['POST', 'TopicController@restoreRevision', 'topics.manage', 'topics.revisions.restore'],
        'topics.runs.action' => ['POST', 'TopicRunController@action', 'topics.manage', 'topic-runs.cancel topic-runs.retry topic-runs.adopt topic-runs.ignore'],
        'topics.runs.show' => ['GET', 'TopicRunController@show', 'topics.manage', 'topic-runs.show'],
        'topics.runs.status' => ['GET', 'TopicRunController@status', 'topics.manage', 'topic-runs.status'],
        'topics.settings' => ['GET', 'TopicSettingsController@index', 'topics.manage', 'topic-settings.show'],
        'topics.settings.rollback' => ['POST', 'TopicSettingsController@rollback', 'topics.manage', 'topic-settings.rollback'],
        'topics.settings.save' => ['POST', 'TopicSettingsController@store', 'topics.manage', 'topic-settings.update'],
        'topics.store' => ['POST', 'TopicController@store', 'topics.manage', 'topics.create'],
        'topics.update' => ['PUT', 'TopicController@update', 'topics.manage', 'topics.update'],
        'authors.create' => ['GET', 'AuthorController@create', 'materials.manage', 'authors.create-schema'],
        'authors.delete' => ['POST', 'AuthorController@destroy', 'materials.manage,materials.delete_library', 'authors.delete'],
        'authors.detail' => ['GET', 'AuthorController@detail', 'materials.manage', 'authors.show'],
        'authors.edit' => ['GET', 'AuthorController@edit', 'materials.manage', 'authors.edit-context authors.edit-schema'],
        'authors.index' => ['GET', 'AuthorController@index', 'materials.manage', 'authors.list'],
        'authors.store' => ['POST', 'AuthorController@store', 'materials.manage', 'authors.create'],
        'authors.update' => ['PUT', 'AuthorController@update', 'materials.manage', 'authors.update'],
        'categories.create' => ['GET', 'CategoryController@create', 'materials.manage', 'categories.create-schema'],
        'categories.delete' => ['POST', 'CategoryController@destroy', 'materials.manage,materials.delete_library', 'categories.delete'],
        'categories.edit' => ['GET', 'CategoryController@edit', 'materials.manage', 'categories.show categories.edit-schema'],
        'categories.index' => ['GET', 'CategoryController@index', 'materials.manage', 'categories.list'],
        'categories.store' => ['POST', 'CategoryController@store', 'materials.manage', 'categories.create'],
        'categories.update' => ['PUT', 'CategoryController@update', 'materials.manage', 'categories.update'],
        'image-libraries.create' => ['GET', 'ImageLibraryController@create', 'materials.manage', 'image-libraries.create-schema'],
        'image-libraries.delete' => ['POST', 'ImageLibraryController@destroy', 'materials.manage,materials.delete_library', 'image-libraries.delete'],
        'image-libraries.detail' => ['GET', 'ImageLibraryController@detail', 'materials.manage', 'image-libraries.show'],
        'image-libraries.detail.update' => ['PUT', 'ImageLibraryController@updateFromDetail', 'materials.manage', 'image-libraries.detail-update'],
        'image-libraries.edit' => ['GET', 'ImageLibraryController@edit', 'materials.manage', 'image-libraries.edit-context image-libraries.edit-schema'],
        'image-libraries.images.create' => ['GET', 'ImageLibraryController@createImageUpload', 'materials.manage', 'image-libraries.items.create-schema'],
        'image-libraries.images.delete' => ['POST', 'ImageLibraryController@destroyImages', 'materials.manage', 'image-libraries.items.delete'],
        'image-libraries.images.tags' => ['PUT', 'ImageLibraryController@updateImageTags', 'materials.manage', 'image-libraries.items.tags.update'],
        'image-libraries.images.upload' => ['POST', 'ImageLibraryController@uploadImages', 'materials.manage', 'image-libraries.items.upload'],
        'image-libraries.index' => ['GET', 'ImageLibraryController@index', 'materials.manage', 'image-libraries.list'],
        'image-libraries.store' => ['POST', 'ImageLibraryController@store', 'materials.manage', 'image-libraries.create'],
        'image-libraries.update' => ['PUT', 'ImageLibraryController@update', 'materials.manage', 'image-libraries.update'],
        'keyword-libraries.create' => ['GET', 'KeywordLibraryController@create', 'materials.manage', 'keyword-libraries.create-schema'],
        'keyword-libraries.delete' => ['POST', 'KeywordLibraryController@destroy', 'materials.manage,materials.delete_library', 'keyword-libraries.delete'],
        'keyword-libraries.detail' => ['GET', 'KeywordLibraryController@detail', 'materials.manage', 'keyword-libraries.show'],
        'keyword-libraries.detail.update' => ['PUT', 'KeywordLibraryController@updateFromDetail', 'materials.manage', 'keyword-libraries.detail-update'],
        'keyword-libraries.edit' => ['GET', 'KeywordLibraryController@edit', 'materials.manage', 'keyword-libraries.edit-context keyword-libraries.edit-schema'],
        'keyword-libraries.import' => ['POST', 'KeywordLibraryController@importKeywords', 'materials.manage', 'keyword-libraries.imports.create'],
        'keyword-libraries.import.create' => ['GET', 'KeywordLibraryController@createImport', 'materials.manage', 'keyword-libraries.imports.create-schema'],
        'keyword-libraries.index' => ['GET', 'KeywordLibraryController@index', 'materials.manage', 'keyword-libraries.list'],
        'keyword-libraries.keywords.create' => ['GET', 'KeywordLibraryController@createKeyword', 'materials.manage', 'keyword-libraries.items.create-schema'],
        'keyword-libraries.keywords.delete' => ['POST', 'KeywordLibraryController@destroyKeywords', 'materials.manage', 'keyword-libraries.items.delete'],
        'keyword-libraries.keywords.store' => ['POST', 'KeywordLibraryController@storeKeyword', 'materials.manage', 'keyword-libraries.items.create'],
        'keyword-libraries.store' => ['POST', 'KeywordLibraryController@store', 'materials.manage', 'keyword-libraries.create'],
        'keyword-libraries.update' => ['PUT', 'KeywordLibraryController@update', 'materials.manage', 'keyword-libraries.update'],
        'materials.index' => ['GET', 'MaterialsController@index', 'materials.manage', 'materials.summary'],
        'title-libraries.ai-generate' => ['GET', 'TitleLibraryController@aiGenerate', 'materials.manage', 'title-libraries.generations.schema'],
        'title-libraries.ai-generate.cancel' => ['POST', 'TitleLibraryController@cancelGeneration', 'materials.manage', 'title-libraries.generations.cancel'],
        'title-libraries.ai-generate.retry' => ['POST', 'TitleLibraryController@retryGeneration', 'materials.manage', 'title-libraries.generations.retry'],
        'title-libraries.ai-generate.status' => ['GET', 'TitleLibraryController@generationStatus', 'materials.manage', 'title-libraries.generations.show'],
        'title-libraries.ai-generate.submit' => ['POST', 'TitleLibraryController@generateWithAi', 'materials.manage', 'title-libraries.generations.create'],
        'title-libraries.create' => ['GET', 'TitleLibraryController@create', 'materials.manage', 'title-libraries.create-schema'],
        'title-libraries.delete' => ['POST', 'TitleLibraryController@destroy', 'materials.manage,materials.delete_library', 'title-libraries.delete'],
        'title-libraries.detail' => ['GET', 'TitleLibraryController@detail', 'materials.manage', 'title-libraries.show'],
        'title-libraries.edit' => ['GET', 'TitleLibraryController@edit', 'materials.manage', 'title-libraries.edit-context title-libraries.edit-schema'],
        'title-libraries.import' => ['POST', 'TitleLibraryController@importTitles', 'materials.manage', 'title-libraries.imports.create'],
        'title-libraries.import.create' => ['GET', 'TitleLibraryController@createImport', 'materials.manage', 'title-libraries.imports.create-schema'],
        'title-libraries.index' => ['GET', 'TitleLibraryController@index', 'materials.manage', 'title-libraries.list'],
        'title-libraries.store' => ['POST', 'TitleLibraryController@store', 'materials.manage', 'title-libraries.create'],
        'title-libraries.titles.create' => ['GET', 'TitleLibraryController@createTitle', 'materials.manage', 'title-libraries.items.create-schema'],
        'title-libraries.titles.delete' => ['POST', 'TitleLibraryController@destroyTitles', 'materials.manage', 'title-libraries.items.delete'],
        'title-libraries.titles.store' => ['POST', 'TitleLibraryController@storeTitle', 'materials.manage', 'title-libraries.items.create'],
        'title-libraries.update' => ['PUT', 'TitleLibraryController@update', 'materials.manage', 'title-libraries.update'],
        'manual-publications.browser-connect.decision' => ['POST', 'BrowserConnectionApprovalController@decision', 'manual_publications.access', 'browser-authorizations.approve browser-authorizations.deny'],
        'manual-publications.browser-connect.show' => ['GET', 'BrowserConnectionApprovalController@show', 'manual_publications.access', 'browser-authorizations.show'],
        'manual-publications.create' => ['GET', 'ManualPublicationController@create', 'manual_publications.access', 'manual-publications.create-schema'],
        'manual-publications.edit' => ['GET', 'ManualPublicationController@edit', 'manual_publications.access', 'manual-publications.edit-context manual-publications.edit-schema'],
        'manual-publications.export' => ['GET', 'ManualPublicationController@export', 'manual_publications.access', 'manual-publications.export'],
        'manual-publications.index' => ['GET', 'ManualPublicationController@index', 'manual_publications.access', 'manual-publications.list'],
        'manual-publications.settings.accounts.store' => ['POST', 'ManualPublicationSettingsController@storeAccount', 'manual_publications.access!', 'manual-publication-settings.accounts.create'],
        'manual-publications.settings.accounts.update' => ['PUT', 'ManualPublicationSettingsController@updateAccount', 'manual_publications.access!', 'manual-publication-settings.accounts.update'],
        'manual-publications.settings.index' => ['GET', 'ManualPublicationSettingsController@index', 'manual_publications.access!', 'manual-publication-settings.show'],
        'manual-publications.settings.personas.store' => ['POST', 'ManualPublicationSettingsController@storePersona', 'manual_publications.access!', 'manual-publication-settings.personas.create'],
        'manual-publications.settings.personas.update' => ['PUT', 'ManualPublicationSettingsController@updatePersona', 'manual_publications.access!', 'manual-publication-settings.personas.update'],
        'manual-publications.show' => ['GET', 'ManualPublicationController@show', 'manual_publications.access', 'manual-publications.show'],
        'manual-publications.store' => ['POST', 'ManualPublicationController@store', 'manual_publications.access', 'manual-publications.create'],
        'manual-publications.transition' => ['POST', 'ManualPublicationController@transition', 'manual_publications.access', 'manual-publications.transition'],
        'manual-publications.update' => ['PUT', 'ManualPublicationController@update', 'manual_publications.access', 'manual-publications.update'],
        'url-changes.articles' => ['GET', 'UrlChangeController@articles', '!', 'url-changes.articles.list'],
        'url-changes.cancel' => ['POST', 'UrlChangeController@cancel', '!', 'url-changes.cancel'],
        'url-changes.confirm' => ['POST', 'UrlChangeController@confirm', '!', 'url-changes.confirm'],
        'url-changes.download' => ['GET', 'UrlChangeController@download', '!', 'url-changes.download'],
        'url-changes.show' => ['GET', 'UrlChangeController@show', '!', 'url-changes.show'],
        'url-changes.status' => ['GET', 'UrlChangeController@status', '!', 'url-changes.status'],
        'url-changes.store' => ['POST', 'UrlChangeController@store', '!', 'url-changes.create'],
        'url-import' => ['GET', 'UrlImportController@index', '!', 'url-imports.list'],
        'url-import.commit' => ['POST', 'UrlImportController@commit', '!', 'url-imports.commit'],
        'url-import.history' => ['GET', 'UrlImportController@history', '!', 'url-imports.history'],
        'url-import.run' => ['POST', 'UrlImportController@run', '!', 'url-imports.run'],
        'url-import.show' => ['GET', 'UrlImportController@show', '!', 'url-imports.show'],
        'url-import.status' => ['GET', 'UrlImportController@status', '!', 'url-imports.status'],
        'url-import.store' => ['POST', 'UrlImportController@store', '!', 'url-imports.create'],
    ];

    public static function definitions(): array
    {
        $actions = [];
        foreach (self::ROUTES + IntelligenceCatalog::ROUTES + DistributionCatalog::ROUTES + SiteCatalog::ROUTES + GovernanceCatalog::ROUTES as $name => [$method,$handler,$guard,$ids]) {
            foreach (explode(' ', $ids) as $id) {
                $actions['content.'.$id] = compact('name', 'handler', 'method', 'guard');
            }
        }

        return $actions;
    }

    public static function available(Admin $actor, string $set): array
    {
        $result = [];
        if (! in_array($set, ['account', 'read'], true)) {
            return [];
        }
        foreach (self::definitions() as $op => $spec) {
            if (in_array($spec['name'], ['manual-publications.create', 'manual-publications.edit', 'manual-publications.store', 'manual-publications.update'], true) && ! $actor->isSuperAdmin()) {
                continue;
            }
            if (in_array($spec['name'], ['topics.settings.save', 'topics.settings.rollback'], true) && ! $actor->canManageProtectedWorkflows()) {
                continue;
            }
            if (str_starts_with($spec['name'], 'ai-workspace') && ! config('geoflow.admin_ui_v3_enabled')) {
                continue;
            }
            if (str_starts_with($spec['name'], 'distribution.hosted-sites.') && ! config('geoflow.hosted_sites.enabled')) {
                continue;
            }
            if (str_starts_with($spec['name'], 'system-updates.') && ! config('geoflow.update_center_enabled', true)) {
                continue;
            }
            if ($set === 'read' && in_array($op, ['content.updater.status', 'content.tokens.list'], true)) {
                continue;
            }
            $guard = $spec['guard'];
            if (str_ends_with($guard, '!') && ! $actor->canManageProtectedWorkflows()) {
                continue;
            }
            $permission = rtrim($guard, '!');
            if ($permission !== '' && ! collect(explode(',', $permission))->every(fn ($item) => $actor->hasPermission($item))) {
                continue;
            }
            if ($set === 'read' && (in_array($op, ManagementOperationRegistry::SITE_DOWNLOADS, true) || str_starts_with($op, 'content.theme-packages.imports.') || $spec['method'] !== 'GET' || in_array($spec['name'], ['link-pool.dashboard.csv', 'distribution.hosted-sites.article-permalink.migration-map', 'ai-workspace.attachments.download', 'ai-workspace.media.show', 'manual-publications.export', 'articles.batch.export-markdown.download', 'url-changes.download', 'url-changes.show', 'manual-publications.browser-connect.show'], true))) {
                continue;
            }
            $result[$op] = $spec['method'] === 'GET' ? 'read' : 'preview_required';
        }

        return $result;
    }

    public static function inputs(array $catalog): array
    {
        $out = [];
        foreach (array_intersect_key(self::definitions(), $catalog) as $op => $spec) {
            $targets = $op === 'content.articles.exports.download' ? ['request_id'] : array_values(array_diff(self::route($spec)->parameterNames(), ['action']));
            if (in_array('token', $targets, true) && isset(SiteCatalog::ROUTES[$spec['name']])) {
                $targets = array_map(fn ($key) => $key === 'token' ? 'request_id' : $key, $targets);
            }
            $out[$op] = ['mode' => $catalog[$op], 'target' => $targets, 'form' => $spec['method'] !== 'GET',
                'file' => match ($spec['name']) {
                    'enterprise-knowledge.editor.images.upload', 'knowledge-bases.media.store', 'knowledge-bases.media.replace', 'articles.editor.images.upload' => '--upload image',
                    'site-settings.theme-packages.imports.store' => '--upload zip',
                    'link-pool.dashboard.csv', 'distribution.hosted-sites.article-permalink.migration-map' => '--output new_file',
                    'link-pool.import.preflight', 'link-pool.import.store' => 'optional --upload file',
                    'link-pool.import.errors' => 'optional --upload file, commit --output new_private_file',
                    'distribution.store', 'distribution.download-package', 'distribution.reveal-secret', 'distribution.rotate-secret',
                    'ai-workspace.protected-actions.execute' => 'commit --output new_private_file',
                    'ai-workspace.attachments.store' => '--upload file',
                    'ai-workspace.attachments.download', 'ai-workspace.media.show' => '--output new_file',
                    'enterprise-knowledge.store', 'knowledge-bases.store', 'knowledge-bases.upload' => 'optional --upload file | --upload-list json',
                    'image-libraries.images.upload' => '--upload image | --upload-list json',
                    'topics.batches.preview' => 'optional --upload csv',
                    'articles.batch.export-markdown.download','manual-publications.export','url-changes.download' => '--output new_file',
                    default => null,
                }];
            if (isset(GovernanceCatalog::ROUTES[$spec['name']])) {
                $out[$op] = GovernanceCatalog::inputs($op, $spec) + $out[$op];
            }
            if (isset(SiteCatalog::ROUTES[$spec['name']])) {
                if ($query = SiteCatalog::queryFields($spec['name'])) {
                    $out[$op]['query_fields'] = $query;
                }
                if ($spec['method'] !== 'GET') {
                    $out[$op]['form_fields'] = SiteCatalog::formFields($spec['name']);
                    if ($spec['name'] === 'site-settings.update' && ! isset($catalog['content.workspace.runtime.update'])) {
                        $out[$op]['form_fields'] = array_values(array_diff($out[$op]['form_fields'], ['analytics_code', 'analytics_code_base64']));
                    }
                }
                if (in_array($op, ManagementOperationRegistry::SITE_DOWNLOADS, true)) {
                    $out[$op]['file'] = '--output new_file';
                }
                if (str_starts_with($op, 'content.themes.')) {
                    $out[$op]['optional_target'] = array_values(array_diff($targets, ['themeId']));
                }
            }
            if ($spec['method'] !== 'GET' && isset(DistributionCatalog::ROUTES[$spec['name']])) {
                $out[$op]['form_fields'] = DistributionCatalog::formFields($spec['name']);
            }
            if ($spec['method'] !== 'GET' && isset(IntelligenceCatalog::ROUTES[$spec['name']])) {
                $out[$op]['form_fields'] = IntelligenceCatalog::formFields($spec['name']);
            }
        }

        return $out;
    }

    public static function route(array $spec): Route
    {
        $route = app('router')->getRoutes()->getByName('admin.'.$spec['name']);
        abort_unless($route && in_array($spec['method'], $route->methods(), true)
            && $route->getActionName() === ($spec['handler'] === 'Closure' ? 'Closure' : 'App\\Http\\Controllers\\Admin\\'.$spec['handler']), 409);

        return clone $route;
    }
}
