<?php

namespace App\Services\Api;

use App\Models\Admin;
use App\Support\Api\ContentCatalog;

/** Server-side ceilings. Existing Web permissions and session grants still apply. */
final class AccountRollout
{
    public const DOMAINS = [
        'personal', 'projects', 'tasks', 'articles', 'topics', 'materials', 'knowledge', 'ai',
        'distribution', 'cities', 'publication', 'links', 'site', 'leads', 'analytics', 'urls',
        'governance', 'updates',
    ];

    public static function domain(string $operation): string
    {
        if (in_array($operation, ['topics.create', 'topics.edit'], true)) {
            return 'tasks';
        }
        if (str_starts_with($operation, 'content.')) {
            static $definitions;
            $definitions ??= ContentCatalog::definitions();
            $operation = $definitions[$operation]['name'] ?? '';
        }

        return match (explode('.', $operation)[0]) {
            'account','browser-clients','entry','login','logout','locale','recent','welcome' => 'personal',
            'projects','members' => 'projects',
            'tasks','regions' => 'tasks',
            'articles','optimization' => 'articles',
            'topics' => 'topics',
            'authors','categories','image-libraries','keyword-libraries','materials','title-libraries' => 'materials',
            'enterprise-knowledge','knowledge-bases' => 'knowledge',
            'ai','ai-models','ai-prompts','ai-source-providers','ai-special-prompts','ai-workspace' => 'ai',
            'distribution' => 'distribution',
            'city-regions','subsite-contents' => 'cities',
            'manual-publications' => 'publication',
            'link-pool' => 'links',
            'site-settings' => 'site',
            'lead-forms','leads' => 'leads',
            'analytics','dashboard' => 'analytics',
            'url-changes','url-import' => 'urls',
            'admin-activity-logs','admin-users','api-tokens','security-settings' => 'governance',
            'system-updates' => 'updates',
            default => '',
        };
    }

    public static function modes(Admin $actor): array
    {
        $closed = array_fill_keys(self::DOMAINS, 'off');
        $raw = config('geoflow.account_rollout', '');
        if ($raw === '') {
            return array_fill_keys(self::DOMAINS, 'write');
        }
        $policy = is_string($raw) ? json_decode($raw, true, 8) : null;
        if (! is_array($policy) || array_diff(array_keys($policy), ['instance_id', 'revision', 'accounts'])
            || ! is_int($policy['revision'] ?? null) || $policy['revision'] < 1
            || ! is_array($policy['accounts'] ?? null) || ($policy['instance_id'] ?? null) !== app(ManagementInstance::class)->id()) {
            return $closed;
        }
        $modes = $policy['accounts'][$actor->id] ?? null;
        if (! is_array($modes) || array_diff_key($modes, $closed)) {
            return $closed;
        }
        foreach ($modes as $mode) {
            if (! in_array($mode, ['read', 'write', 'off'], true)) {
                return $closed;
            }
        }

        return $modes + $closed;
    }

    public static function grant(Admin $actor): string
    {
        $raw = config('geoflow.account_rollout', '');

        return AccountSession::signature($actor).($raw === '' ? '' : ':'.hash('sha256', (string) $raw));
    }

    public static function permits(Admin $actor, string $domain, bool $write = false): bool
    {
        $mode = self::modes($actor)[$domain] ?? 'off';

        return $mode === 'write' || (! $write && $mode === 'read');
    }

    public static function filter(Admin $actor, array $catalog): array
    {
        if (config('geoflow.account_rollout', '') === '') {
            return $catalog;
        }
        $modes = self::modes($actor);
        // Exports, secret-bearing views and protected downloads follow the existing read package.
        $safe = ContentCatalog::available($actor, 'read');

        return array_filter($catalog, static function ($access, $op) use ($modes, $safe) {
            $mode = $modes[self::domain($op)] ?? 'off';

            return $mode === 'write' || ($mode === 'read' && $access === 'read' && $op !== 'leads.export' && (! str_starts_with($op, 'content.') || isset($safe[$op])));
        }, ARRAY_FILTER_USE_BOTH);
    }
}
