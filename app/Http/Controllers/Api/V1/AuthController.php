<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Api\Contracts\ApiResponse;
use App\Http\Controllers\Api\ApiBaseController;
use App\Http\Requests\Api\V1\Auth\LoginRequest;
use App\Http\Resources\V1\EmployeeResource;
use App\Models\BlockedIp;
use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class AuthController extends ApiBaseController
{
    private const AUTO_BLOCK_THRESHOLD = 10;

    private const AUTO_BLOCK_MINUTES = 60;

    /**
     * Start a cookie-based session for an active employee.
     */
    public function login(LoginRequest $request): ApiResponse
    {
        $ip = (string) $request->ip();
        $username = (string) $request->input('username');
        $userAgent = mb_substr((string) $request->userAgent(), 0, 255);

        if (! Auth::guard('employee')->attempt($request->credentials(), $request->boolean('remember'))) {
            $failKey = "login_failures:{$ip}";
            $attempts = (int) Cache::get($failKey, 0) + 1;
            Cache::put($failKey, $attempts, now()->addMinutes(15));

            activity('auth')
                ->event('login_failed')
                ->withProperties([
                    'username' => $username,
                    'ip' => $ip,
                    'user_agent' => $userAgent,
                    'attempts' => $attempts,
                ])
                ->log("Failed login attempt for username: {$username}");

            if ($attempts >= self::AUTO_BLOCK_THRESHOLD) {
                BlockedIp::updateOrCreate(
                    ['ip_address' => $ip],
                    [
                        'reason' => 'Auto-blocked after '.self::AUTO_BLOCK_THRESHOLD.' failed login attempts',
                        'attempts_count' => $attempts,
                        'expires_at' => now()->addMinutes(self::AUTO_BLOCK_MINUTES),
                    ]
                );
                Cache::forget(BlockedIp::cacheKey($ip));

                activity('security')
                    ->event('ip_auto_blocked')
                    ->withProperties([
                        'ip' => $ip,
                        'attempts' => $attempts,
                        'expires_in_minutes' => self::AUTO_BLOCK_MINUTES,
                    ])
                    ->log("IP {$ip} auto-blocked after {$attempts} failed login attempts");
            }

            throw ValidationException::withMessages([
                'username' => __('auth.failed'),
            ]);
        }

        Cache::forget("login_failures:{$ip}");
        $request->session()->regenerate();

        /** @var Employee $employee */
        $employee = Auth::guard('employee')->user();

        activity('auth')
            ->causedBy($employee)
            ->event('login_success')
            ->withProperties([
                'ip' => $ip,
                'user_agent' => $userAgent,
            ])
            ->log("{$employee->name} logged in");

        return $this->respondSuccess($this->employeeData($employee), 'Logged in successfully');
    }

    /**
     * Return the authenticated employee with roles and permissions.
     */
    public function me(Request $request): ApiResponse
    {
        return $this->respondSuccess($this->employeeData($request->user('employee')));
    }

    /**
     * End the current session.
     */
    public function logout(Request $request): ApiResponse
    {
        $employee = $request->user('employee');
        if ($employee) {
            activity('auth')
                ->causedBy($employee)
                ->event('logout')
                ->withProperties([
                    'ip' => (string) $request->ip(),
                    'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                ])
                ->log("{$employee->name} logged out");
        }

        Auth::guard('employee')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $this->respondSuccess(null, 'Logged out successfully');
    }

    /**
     * @return array<string, mixed>
     */
    private function employeeData(Employee $employee): array
    {
        $employee->loadMissing('roles.permissions', 'permissions');

        return (new EmployeeResource($employee))->resolve();
    }
}
