<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Api\Contracts\ApiResponse;
use App\Http\Controllers\Api\ApiBaseController;
use App\Models\BlockedIp;
use App\Models\Employee;
use Illuminate\Http\Request;
use Spatie\Activitylog\Models\Activity;

class ActivityLogController extends ApiBaseController
{
    public function index(Request $request): ApiResponse
    {
        $this->authorizeAdmin($request);

        $query = Activity::query()
            ->with(['causer'])
            ->latest('id');

        if ($request->filled('log_name')) {
            $query->where('log_name', $request->string('log_name')->toString());
        }

        if ($request->filled('event')) {
            $query->where('event', $request->string('event')->toString());
        }

        if ($request->filled('causer_id')) {
            $query->where('causer_type', Employee::class)
                ->where('causer_id', (int) $request->input('causer_id'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->string('date_from')->toString());
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->string('date_to')->toString());
        }

        if ($request->filled('search')) {
            $search = trim($request->string('search')->toString());
            $query->where(function ($q) use ($search) {
                $q->where('description', 'like', "%{$search}%")
                    ->orWhere('event', 'like', "%{$search}%")
                    ->orWhere('properties', 'like', "%{$search}%");
            });
        }

        $logs = $query->paginate(min(100, max(10, (int) $request->input('per_page', 25))));

        $today = now()->startOfDay();
        $stats = [
            'today_logins' => Activity::where('log_name', 'auth')
                ->where('event', 'login_success')
                ->where('created_at', '>=', $today)
                ->count(),
            'today_failed' => Activity::where('log_name', 'auth')
                ->where('event', 'login_failed')
                ->where('created_at', '>=', $today)
                ->count(),
            'active_blocked_ips' => BlockedIp::active()->count(),
            'today_actions' => Activity::where('created_at', '>=', $today)->count(),
        ];

        $employees = Employee::select('id', 'name', 'username', 'role')
            ->orderBy('name')
            ->get();

        return $this->respondSuccess([
            'logs' => $logs->items(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
            ],
            'stats' => $stats,
            'employees' => $employees,
        ]);
    }

    public function blockedIps(Request $request): ApiResponse
    {
        $this->authorizeAdmin($request);

        $ips = BlockedIp::with('blocker:id,name,username')
            ->latest('id')
            ->get();

        return $this->respondSuccess($ips);
    }

    public function blockIp(Request $request): ApiResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'ip_address' => ['required', 'ip'],
            'reason' => ['nullable', 'string', 'max:255'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:525600'],
        ]);

        /** @var Employee $admin */
        $admin = $request->user('employee');

        $expiresAt = isset($data['duration_minutes'])
            ? now()->addMinutes((int) $data['duration_minutes'])
            : null;

        $blocked = BlockedIp::updateOrCreate(
            ['ip_address' => $data['ip_address']],
            [
                'reason' => $data['reason'] ?: 'Manually blocked by administrator',
                'blocked_by' => $admin->id,
                'expires_at' => $expiresAt,
            ]
        );

        BlockedIp::clearCache($data['ip_address']);

        activity('security')
            ->causedBy($admin)
            ->event('ip_blocked')
            ->withProperties([
                'ip' => $data['ip_address'],
                'reason' => $blocked->reason,
                'expires_at' => $expiresAt?->toIso8601String(),
            ])
            ->log("{$admin->name} blocked IP {$data['ip_address']}");

        return $this->respondSuccess($blocked->load('blocker:id,name,username'), 'IP address blocked successfully');
    }

    public function unblockIp(Request $request, BlockedIp $blockedIp): ApiResponse
    {
        $this->authorizeAdmin($request);

        /** @var Employee $admin */
        $admin = $request->user('employee');
        $ip = $blockedIp->ip_address;

        $blockedIp->delete();
        BlockedIp::clearCache($ip);

        activity('security')
            ->causedBy($admin)
            ->event('ip_unblocked')
            ->withProperties(['ip' => $ip])
            ->log("{$admin->name} unblocked IP {$ip}");

        return $this->respondSuccess(null, 'IP address unblocked successfully');
    }

    private function authorizeAdmin(Request $request): void
    {
        /** @var Employee|null $employee */
        $employee = $request->user('employee');

        if (! $employee || ! $employee->isAdmin()) {
            abort(403, 'Unauthorized. Admin access required.');
        }
    }
}
