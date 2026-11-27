<?php

namespace App\Http\Middleware;

use App\Models\BlockedIp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckBlockedIp
{
    public function handle(Request $request, Closure $next): Response
    {
        $ip = (string) $request->ip();

        if (BlockedIp::isBlocked($ip)) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Your IP address has been temporarily blocked due to suspicious activity.',
                    'data' => null,
                    'errors' => null,
                    'meta' => null,
                ], 403);
            }

            abort(403, 'Access denied. Your IP address is blocked.');
        }

        return $next($request);
    }
}
