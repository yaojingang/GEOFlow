<?php

namespace App\Http\Middleware;

use App\Http\ApiAuthContext;
use App\Services\Api\AccountPersonal;
use App\Services\Api\AccountRollout;
use App\Services\Api\AccountSession;
use App\Support\AdminActivityLogger;
use App\Support\AdminWeb;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateAccountSession
{
    public function handle(Request $request, Closure $next): Response
    {
        [$actor,$token] = app(AccountSession::class)->authenticate($request->bearerToken());
        $method = $request->route()->getActionMethod();
        if ($method === 'projects') {
            abort_unless(AccountRollout::permits($actor, 'projects'), 403);
        }
        if (in_array($method, ['regions', 'tasks', 'show', 'review', 'preview', 'update', 'enqueue'], true)) {
            abort_unless(AccountRollout::permits($actor, 'tasks', in_array($method, ['review', 'preview', 'update', 'enqueue'], true)), 403);
        }
        $request->attributes->set('api_auth', new ApiAuthContext($token, (int) $actor->id));
        $request->attributes->set('account_actor', $actor);
        $originalLocale = app()->getLocale();
        $locale = Cache::get(AccountPersonal::localeKey($token['id']));
        if (is_string($locale) && AdminWeb::isSupportedLocale($locale)) {
            app()->setLocale($locale);
        }
        $op = $request->input('action');
        $sensitive = $op === 'account.password.update' || ($request->input('mode') === 'apply' && in_array($op, ['optimization.start', 'optimization.apply', 'optimization.cancel', 'optimization.rollback', 'browser-clients.revoke'], true));
        // 这些动作在数据库事务内校验口令，失败会连同数据库限流计数一起回滚，必须在事务外单独计数。
        $passwordCheck = $request->input('mode') === 'apply' && in_array($op, ['content.tokens.create', 'content.security-settings.password.update', 'content.workspace.protected-actions.execute'], true);
        $limit = match (true) {
            $sensitive => 'admin-sensitive',
            $passwordCheck => 'account-password-check',
            $op === 'account.recent.list' => 'admin-recent-read',
            default => null,
        };
        try {
            $response = $limit ? app(ThrottleRequests::class)->handle($request, $next, $limit) : $next($request);
        } finally {
            if (app()->getLocale() !== $originalLocale) {
                app()->setLocale($originalLocale);
            }
        }
        if ($request->isMethod('POST')) {
            $id = (string) $request->header('X-Client-Request-Id');
            AdminActivityLogger::logFromRequest($request, $actor, 'account.'.($request->attributes->get('account_action') ?? $request->route()->getActionMethod()), [
                'request_id' => $request->attributes->get('request_id'),
                'client_request_id' => preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{7,127}$/D', $id) ? $id : null,
                'http_status' => $response->getStatusCode(),
                'success' => $response->isSuccessful() && ! $request->attributes->get('account_action_failed', false),
                'permission_set' => $token['scopes'][1],
            ]);
        }
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
