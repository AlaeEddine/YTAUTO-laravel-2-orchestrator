<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Optional IP allowlist for the administration dashboard. When
 * PIPELINE_ADMIN_IPS is empty every request is allowed (typical behind
 * an internal network or authenticating reverse proxy). Behind a proxy,
 * trust the proxy headers in TrustProxies configuration first.
 */
class AllowlistGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $allowed = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) config('pipeline.admin_ips', ''))
        )));

        if ($allowed !== []) {
            $ip = $request->ip();

            if ($ip === null || ! in_array($ip, $allowed, true)) {
                abort(403, 'Dashboard access restricted (PIPELINE_ADMIN_IPS).');
            }
        }

        return $next($request);
    }
}
