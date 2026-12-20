<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Http\Middleware;

use App\Modules\MobileApp\Models\MobileCustomer;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer token of an app customer (Sanctum). Any other token (an employee's, a revoked one) gets 401;
 * a blocked customer gets 403. Pass "optional" to let guests through with no user.
 */
class AuthenticateMobileCustomer
{
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $customer = $request->bearerToken() ? Auth::guard('sanctum')->user() : null;

        if (! $customer instanceof MobileCustomer) {
            if ($mode === 'optional') {
                return $next($request);
            }

            return $this->error('Unauthenticated.', 401);
        }

        if (! $customer->isActive()) {
            return $this->error(__('mobile-app::messages.account_blocked'), 403, 'account_blocked');
        }

        $request->setUserResolver(fn () => $customer);

        // At most one write a minute per customer.
        if (! $customer->last_seen_at || $customer->last_seen_at->lt(now()->subMinute())) {
            $customer->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        return $next($request);
    }

    /**
     * Same envelope as every other API response.
     */
    private function error(string $message, int $status, ?string $code = null): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'data' => null,
            'errors' => $code ? ['code' => [$code]] : null,
            'meta' => null,
        ], $status);
    }
}
