<?php

namespace App\Http\Controllers;

use App\Http\Resources\V1\EmployeeResource;
use App\Models\Employee;
use App\Services\BrandingService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AdminSpaController extends Controller
{
    /**
     * Serve the admin SPA shell with the signed-in employee and the tenant branding inlined
     * (same payloads as GET /api/v1/auth/me and /api/v1/branding), so the panel's first paint
     * already has the right user, colors and logo. Guests and inactive accounts get a null user.
     */
    public function __invoke(Request $request, BrandingService $branding): Response
    {
        $bootBranding = $branding->payload();

        return response()
            ->view('admin', [
                'bootUser' => $this->bootUser($request->user('employee')),
                'bootBranding' => $bootBranding,
                'brandingCss' => $branding->adminCssVariables($bootBranding),
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function bootUser(?Employee $employee): ?array
    {
        if ($employee === null || ! $employee->is_active) {
            return null;
        }

        $employee->loadMissing('roles.permissions', 'permissions');

        return (new EmployeeResource($employee))->resolve();
    }
}
