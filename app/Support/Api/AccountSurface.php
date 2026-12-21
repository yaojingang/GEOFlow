<?php

namespace App\Support\Api;

use App\Services\Api\AccountManagement;
use App\Services\Api\AccountRollout;
use Illuminate\Routing\Route;
use LogicException;

/** Route aliases share an implementation. Presence here never grants access. */
final class AccountSurface
{
    private const ADAPTERS = [
        'entry' => 'account.session',
        'login' => 'account.info',
        'login.attempt' => 'account.login',
        'logout' => 'account.logout',
        'account.browser-clients.destroy' => 'browser-clients.revoke',
        'account.browser-clients.index' => 'browser-clients.list',
        'account.password.update' => 'account.password.update',
        'account.profile.update' => 'account.profile.update',
        'account.show' => 'account.show',
        'locale.switch' => 'account.locale.update',
        'recent.index' => 'account.recent.list',
        'welcome.dismiss' => 'account.welcome.dismiss',
        'projects.create' => 'projects.options',
        'projects.edit' => 'projects.get projects.options',
        'projects.index' => 'projects.index projects.list',
        'projects.members.destroy' => 'members.remove',
        'projects.members.quick-client' => 'members.quick-client',
        'projects.members.store' => 'members.add',
        'projects.members.update' => 'members.export',
        'projects.show' => 'projects.get members.list',
        'projects.store' => 'projects.create',
        'projects.toggle-status' => 'projects.archive projects.restore',
        'projects.update' => 'projects.update',
        'tasks.batch' => 'tasks.enqueue tasks.stop',
        'tasks.create' => 'tasks.options regions.search',
        'tasks.delete' => 'tasks.delete',
        'tasks.edit' => 'tasks.show tasks.form tasks.options',
        'tasks.health' => 'tasks.health',
        'tasks.index' => 'tasks.list tasks.trash',
        'tasks.jobs' => 'tasks.jobs',
        'tasks.restore' => 'tasks.restore',
        'tasks.store' => 'tasks.create topics.create',
        'tasks.title-readiness' => 'tasks.readiness',
        'tasks.toggle-status' => 'tasks.start tasks.stop',
        'tasks.update' => 'tasks.update tasks.edit topics.edit',
        'tasks.workers' => 'tasks.workers',
        'lead-forms.create' => 'lead-forms.create-schema',
        'lead-forms.delete' => 'lead-forms.delete',
        'lead-forms.edit' => 'lead-forms.show lead-forms.edit-schema',
        'lead-forms.index' => 'lead-forms.list',
        'lead-forms.store' => 'lead-forms.create',
        'lead-forms.toggle-status' => 'lead-forms.status.update',
        'lead-forms.update' => 'lead-forms.update',
        'leads.export' => 'leads.export',
        'leads.index' => 'leads.list',
        'leads.show' => 'leads.show',
        'leads.update' => 'leads.update',
        'articles.ai-quality.optimization.apply' => 'optimization.apply',
        'articles.ai-quality.optimization.cancel' => 'optimization.cancel',
        'articles.ai-quality.optimization.candidate' => 'optimization.candidate',
        'articles.ai-quality.optimization.rollback' => 'optimization.rollback',
        'articles.ai-quality.optimization.store' => 'optimization.start optimization.status',
    ];

    private const SPECIAL = [
        'account.session' => 'account whoami', 'account.info' => 'account info', 'account.login' => 'login --permission-set account', 'account.logout' => 'account logout',
        'projects.list' => 'account project list', 'regions.search' => 'account region search', 'tasks.list' => 'account task list', 'tasks.show' => 'account task get',
        'tasks.update' => 'account task update', 'tasks.enqueue' => 'account task enqueue', 'leads.export' => 'account leads export',
    ];

    public static function mapping(): array
    {
        $mapping = [];
        foreach (self::ADAPTERS as $name => $ops) {
            $mapping[$name] = explode(' ', $ops);
        }
        foreach (ContentCatalog::definitions() as $op => $spec) {
            ContentCatalog::route($spec);
            $mapping[$spec['name']][] = $op;
        }
        foreach (GovernanceCatalog::RETIRED as $name) {
            $mapping[$name] = [];
        }
        ksort($mapping);

        return $mapping;
    }

    public static function index(array $mapping): array
    {
        $modes = array_fill_keys(AccountManagement::READS, 'read') + array_fill_keys(AccountManagement::WRITES, 'preview_required');
        foreach (ContentCatalog::definitions() as $op => $spec) {
            $modes[$op] = $spec['method'] === 'GET' ? 'read' : 'preview_required';
        }
        $modes += array_fill_keys(['regions.search', 'projects.list', 'tasks.list', 'tasks.show'], 'read')
             + array_fill_keys(['tasks.update', 'tasks.enqueue'], 'preview_required')
             + array_fill_keys(['account.session', 'account.info', 'account.login', 'account.logout'], 'session');
        $ops = [];
        foreach ($mapping as $name => $actions) {
            foreach ($actions as $op) {
                $domain = AccountRollout::domain($op);
                if ($domain === '' || ! isset($modes[$op])) {
                    throw new LogicException("Unmapped account action: $op");
                }
                $ops[$op] ??= ['domain' => $domain, 'mode' => $modes[$op], 'cli' => self::SPECIAL[$op] ?? 'account manage '.$op, 'routes' => []];
                $ops[$op]['routes'][] = 'admin.'.$name;
            }
        }
        if (array_diff_key($modes, $ops)) {
            throw new LogicException('Orphan account actions: '.implode(',', array_keys(array_diff_key($modes, $ops))));
        }
        ksort($ops);

        return $ops;
    }

    public static function route(Route $route, array $mapping): array
    {
        $name = substr($route->getName(), 6);
        if (! array_key_exists($name, $mapping)) {
            throw new LogicException("No account mapping for admin.$name");
        }
        $retired = in_array($name, GovernanceCatalog::RETIRED, true);
        if ($retired !== str_ends_with($route->getActionName(), '@retired')) {
            throw new LogicException("Retirement mismatch for admin.$name");
        }
        $guards = array_values(array_filter($route->gatherMiddleware(), fn ($m) => str_starts_with($m, 'admin.') || str_starts_with($m, 'throttle:')));

        return ['remote_coverage' => $retired ? 'retired' : ($name === 'tasks.batch' ? 'per_target' : 'mapped'), 'account_operations' => $mapping[$name], 'guards' => $guards];
    }
}
