<?php

namespace App\Services\Api;

use App\Models\Admin;
use App\Support\Api\ContentCatalog;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\ViewErrorBag;

final class ContentAction
{
    public function __construct(private ContentResult $result) {}

    /** Reuse the named action and its FormRequest, binding, permission and rate policies. No Web login or cookie. */
    public function execute(Admin $actor, array $args): array
    {
        $spec = $args['spec'];
        $route = ContentCatalog::route($spec);
        $route->flushController();
        $parent = request();
        if (in_array('token', $route->parameterNames(), true) && str_starts_with($spec['name'], 'site-settings.theme-packages.')) {
            $args['target']['token'] = app(SiteTargets::class)->packageToken($actor, $args);
            unset($args['target']['request_id']);
        }
        $url = route($route->getName(), $args['target']);
        if ($args['query']) {
            $url .= '?'.http_build_query($args['query'], '', '&', PHP_QUERY_RFC3986);
        }
        $files = [];
        if ($args['file']) {
            $files = match ($spec['name']) {
                'site-settings.theme-packages.imports.store' => ['package_file' => $args['file']],
                'enterprise-knowledge.store' => ['enterprise_files' => is_array($args['file']) ? $args['file'] : [$args['file']]],
                'knowledge-bases.store', 'knowledge-bases.upload' => ['knowledge_files' => is_array($args['file']) ? $args['file'] : [$args['file']]],
                'link-pool.import.errors', 'link-pool.import.store', 'link-pool.import.preflight', 'ai-workspace.attachments.store' => ['file' => $args['file']],
                'enterprise-knowledge.editor.images.upload','knowledge-bases.media.store','knowledge-bases.media.replace','articles.editor.images.upload' => ['image' => $args['file']],
                'topics.batches.preview' => ['csv' => $args['file']],
                default => ['images' => is_array($args['file']) ? $args['file'] : [$args['file']]],
            };
        }
        $request = Request::create($url, $spec['method'], $args['form'], [], $files, [
            'REMOTE_ADDR' => $parent->ip(), 'HTTP_ACCEPT' => $spec['name'] === 'topics.settings' ? 'text/html' : 'application/json',
        ]);
        abort_unless($route->matches($request), 422);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $request->setUserResolver(fn ($guard = null) => in_array($guard, ['admin', null], true) ? $actor : null);
        $token = $parent->attributes->get('api_auth')->token['id'];
        if (str_starts_with($spec['name'], 'system-updates.updater.')) {
            $request->attributes->set('management_account_token_id', (int) $token);
        }
        $key = 'content-form:'.$actor->id.':'.$token;
        $session = new Store('account-action', new ArraySessionHandler(30));
        $session->start();
        if (str_starts_with($spec['name'], 'topics.batches.')) {
            $session->put(Cache::get($key, []));
        }
        if ($spec['name'] === 'ai-workspace.messages.store' && isset($args['query']['project_id'])) {
            $session->put('admin_active_project_id', (int) $args['query']['project_id']);
        }
        $request->setLaravelSession($session);
        $guards = [];
        foreach ($route->gatherMiddleware() as $middleware) {
            if (in_array($middleware, ['web', 'admin.locale', 'admin.auth', 'admin.activity', 'admin.recent'], true)) {
                continue;
            }
            $type = explode(':', $middleware)[0];
            abort_unless(in_array($type, ['site.locale', 'hosted-sites.enabled', 'admin.ui-v3', 'admin.permission', 'admin.super', 'throttle', 'signed'], true), 409);
            $guards[] = app('router')->resolveMiddleware([$middleware])[0];
        }
        $locale = app()->getLocale();
        $guard = Auth::guard('admin');
        $previous = $guard->hasUser() ? $guard->user() : null;
        $redirect = app('redirect');
        $localRedirect = clone $redirect;
        $localRedirect->setSession($session);
        $view = app('view');
        $errors = $view->shared('errors');
        try {
            app()->instance('request', $request);
            app()->instance('redirect', $localRedirect);
            Facade::clearResolvedInstance('request');
            Facade::clearResolvedInstance('redirect');
            $view->share('errors', new ViewErrorBag);
            $guard->setUser($actor);
            $response = app(Pipeline::class)->send($request)->through($guards)->then(function ($request) use ($route, $actor, $session, $spec, $args) {
                if ($spec['name'] === 'api-tokens.store') {
                    $password = $request->input('current_password');
                    abort_unless(is_string($password) && Hash::check($password, $actor->password), 403);
                    $request->request->remove('current_password');
                }
                app('router')->substituteBindings($route);
                app('router')->substituteImplicitBindings($route);

                return response()->json($this->result->present($actor, $route->run(), $session, $spec['name'], $args['offset']));
            });
            $data = $response->getData(true);
            if ($spec['name'] === 'topics.batches.preview') {
                Cache::put($key, collect($session->all())->only(['topic_batch_form'])->all(), now()->addMinutes(30));
            }

            return $data;
        } finally {
            app()->setLocale($locale);
            $previous ? $guard->setUser($previous) : $guard->forgetUser();
            app()->instance('request', $parent);
            app()->instance('redirect', $redirect);
            Facade::clearResolvedInstance('request');
            Facade::clearResolvedInstance('redirect');
            $view->share('errors', $errors);
        }
    }
}
