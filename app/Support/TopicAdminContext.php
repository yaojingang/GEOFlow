<?php

namespace App\Support;

use App\Models\Admin;
use App\Models\HostedSiteProfile;
use App\Services\Admin\ProjectContextResolver;
use App\Services\Topics\TopicService;
use Illuminate\Http\Request;

final class TopicAdminContext
{
    public static function actor(): Admin
    {
        $actor = auth('admin')->user();
        abort_unless($actor instanceof Admin, 403);

        return $actor;
    }

    public static function site(Request $request, ?string $fixed = null): string
    {
        $actor = self::actor();
        $sites = self::sites();
        $defaultKey = array_key_first($sites);
        $key = $fixed ?? ($request->filled('site') ? (string) $request->input('site') : $defaultKey);
        if (! is_string($key) || $key === '') {
            abort(403, 'Forbidden');
        }
        abort_unless(app(ProjectContextResolver::class)->canAccessSiteKey($actor, $key), 403);
        app(TopicService::class)->assertValidSite($key);

        return $key;
    }

    public static function optionalSite(Request $request): ?string
    {
        $actor = self::actor();
        $sites = self::sites();
        if ($sites === []) {
            if ($request->filled('site')) {
                abort(403, 'Forbidden');
            }

            return null;
        }

        return self::site($request);
    }

    public static function sites(): array
    {
        $actor = self::actor();
        $resolver = app(ProjectContextResolver::class);
        $sites = [];

        if ($resolver->canAccessSiteKey($actor, 'primary')) {
            $sites['primary'] = '主站';
        }

        if ($actor->canManageProtectedWorkflows()) {
            foreach (HostedSiteProfile::query()->orderBy('id')->get(['id', 'hostname']) as $profile) {
                $sites['hosted:'.$profile->id] = $profile->hostname;
            }

            return $sites;
        }

        $hostedIds = [];
        foreach ($resolver->visibleProjects($actor, true) as $project) {
            $hostedIds = array_merge($hostedIds, $project->hostedSiteProfileIds());
        }
        $hostedIds = array_values(array_unique($hostedIds));
        if ($hostedIds !== []) {
            foreach (HostedSiteProfile::query()->whereIn('id', $hostedIds)->orderBy('id')->get(['id', 'hostname']) as $profile) {
                $sites['hosted:'.$profile->id] = $profile->hostname;
            }
        }

        return $sites;
    }

    public static function viewData(string $site): array
    {
        return ['pageTitle' => '专题管理', 'activeMenu' => 'articles', 'adminSiteName' => AdminWeb::siteName(), 'site' => $site, 'sites' => self::sites()];
    }
}
