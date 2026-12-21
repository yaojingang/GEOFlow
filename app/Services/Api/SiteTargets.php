<?php

namespace App\Services\Api;

use App\Models\Admin;
use App\Models\AiVisibilityCompetitor;
use App\Models\AiVisibilityRun;
use App\Models\AiVisibilityTopic;
use App\Models\Keyword;
use App\Models\ManagementOperation;
use App\Models\SensitiveWord;
use App\Models\SiteSetting;
use App\Models\SiteThemeReplication;
use App\Models\UrlChangeRequest;
use App\Support\Site\SiteThemeCatalog;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

final class SiteTargets
{
    /** Keep expiring Web package handles inside the encrypted result. */
    public function packageToken(Admin $actor, array $args): string
    {
        $kind = $args['spec']['name'] === 'site-settings.theme-packages.exports.download' ? 'exports' : 'imports';
        $record = ManagementOperation::query()->where('instance_id', app(ManagementInstance::class)->id())
            ->where('admin_id', $actor->id)->where('operation', 'content.theme-packages.'.$kind.'.create')
            ->where('client_request_id', $args['target']['request_id'])->where('state', 'succeeded')->firstOrFail();
        app(AccountContent::class)->authorizeReceipt($actor, $record);
        $token = Crypt::decrypt($record->result['protected'])['package_handle'] ?? null;
        abort_unless(is_string($token) && preg_match('/^[a-zA-Z0-9]{40}$/D', $token), 404);

        return $token;
    }

    public function snapshot(Admin $actor, array $args, bool $lock): string
    {
        $name = $args['spec']['name'];
        $target = $args['target'];
        $form = $args['form'];
        $state = [];
        foreach (['replicationId' => SiteThemeReplication::class, 'wordId' => SensitiveWord::class, 'competitor' => AiVisibilityCompetitor::class] as $key => $model) {
            if (isset($target[$key])) {
                $state[] = $model::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($target[$key])->getRawOriginal();
            }
        }
        if (isset($target['request_id'])) {
            $state[] = $this->packageToken($actor, $args);
        }
        if ($name === 'site-settings.theme' && ! $actor->canManageProtectedWorkflows()) {
            $selected = $form['active_theme'] ?? '';
            abort_unless(is_string($selected), 422);
            $theme = collect(app(SiteThemeCatalog::class)->all())->firstWhere('id', $selected);
            abort_if(($theme['source'] ?? null) === 'installed', 403);
        }
        if ($name === 'site-settings.article-permalink.activate' && isset($form['change_id'])) {
            abort_unless(is_string($form['change_id']) && Str::isUuid($form['change_id']), 422);
            $state[] = UrlChangeRequest::where('admin_id', $actor->id)->where('operation', 'primary')->findOrFail($form['change_id'])->getRawOriginal();
        }
        if (str_starts_with($name, 'site-settings.')) {
            $keys = match ($name) {
                'site-settings.ai-workspace.update' => ['ai_workspace_runtime_enabled'],
                'site-settings.friend-links.update' => ['friend_links'],
                'site-settings.themes.library' => ['active_theme', SiteThemeCatalog::LIBRARY_STATE_KEY],
                default => [...ManagementSiteQuery::PUBLIC_FIELDS, 'site_title', 'admin_base_path', 'analytics_code', 'active_theme'],
            };
            $state[] = SiteSetting::query()->whereIn('setting_key', $keys)->orderBy('setting_key')->pluck('setting_value', 'setting_key')->all();
        }
        if ($name === 'analytics.ai-visibility.collect' && isset($form['keyword_ids'])) {
            validator($form, ['keyword_ids' => 'array|max:50', 'keyword_ids.*' => 'integer'])->validate();
            $state[] = Keyword::whereKey($form['keyword_ids'])->orderBy('id')->pluck('keyword', 'id')->all();
        }
        if (in_array($name, ['analytics.ai-visibility.assign-topic', 'analytics.ai-visibility.search'], true)) {
            foreach (['topic_id' => AiVisibilityTopic::class, 'run_id' => AiVisibilityRun::class] as $key => $model) {
                if (isset($form[$key])) {
                    abort_unless(filter_var($form[$key], FILTER_VALIDATE_INT), 422);
                    $state[] = $model::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($form[$key])->getRawOriginal();
                }
            }
        }

        return hash('sha256', serialize($state));
    }
}
