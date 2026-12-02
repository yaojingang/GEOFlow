<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Services\Admin\AdminAuthorizationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminPermission
{
    public function __construct(
        private readonly AdminAuthorizationService $authorization,
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $admin = $request->user('admin');
        if (! $admin instanceof Admin || $permissions === []) {
            abort(403, 'Forbidden');
        }

        foreach ($permissions as $permission) {
            if (! $this->authorization->allows($admin, $permission)) {
                abort(403, 'Forbidden');
            }
        }

        return $next($request);
    }
}
