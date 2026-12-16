<?php

namespace App\Http\Middleware;

use App\Helpers\ClientIp;
use App\Services\SecurityAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs on every API call:
 * - refuses addresses on the Security page's blocked list;
 * - after the response is sent, records writes (POST/PUT/PATCH/DELETE) made
 *   by a signed-in user in the request audit trail.
 */
class SecurityGate
{
    /** Writes not worth an audit row: background housekeeping the app makes on its own. */
    private const UNAUDITED_PATHS = [
        'api/replacement-obligations/reconcile',
        'api/auth/refresh',
        'api/auth/auto-login',
        'api/auth/login',   // recorded as a sign-in (or failed sign-in) instead
        'api/auth/logout',  // recorded as a sign-out
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (SecurityAudit::isBlockedIp(ClientIp::of($request))) {
            return response()->json([
                'error' => 'Access from your network has been blocked. Contact the system administrator.',
                'code' => 'IP_BLOCKED',
            ], 403);
        }

        $request->attributes->set('audit_started_at', microtime(true));
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if ($request->isMethodSafe()) return;
        if (in_array($request->path(), self::UNAUDITED_PATHS, true)) return;

        $started = (float) $request->attributes->get('audit_started_at', microtime(true));
        SecurityAudit::recordRequest(
            $request,
            $response->getStatusCode(),
            (int) round((microtime(true) - $started) * 1000)
        );
    }
}
