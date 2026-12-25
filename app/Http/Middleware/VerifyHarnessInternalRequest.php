<?php

namespace App\Http\Middleware;

use App\Services\AiWorkspace\Harness\HarnessRequestSigner;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 校验 DeepSeek Harness 侧边车发往 Laravel 内部网关的 HMAC-SHA256 签名。
 */
final class VerifyHarnessInternalRequest
{
    public function __construct(
        private readonly HarnessRequestSigner $signer,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // 公开入口的 Nginx 会带上这个 FastCGI 参数，请求头无法伪造或去掉它。内部回调不能从公开入口进来。
        abort_if($request->server('GEOFLOW_PUBLIC_ENTRY') === '1', 404);

        if (! $this->signer->verifyRequest($request)) {
            return response()->json([
                'error' => 'invalid_harness_signature',
                'message' => 'Unauthorized internal harness request.',
            ], 401);
        }

        return $next($request);
    }
}
