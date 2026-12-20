<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Http\Controllers;

use App\Http\Api\Contracts\ApiResponse;
use App\Http\Controllers\Api\ApiBaseController;
use App\Models\Lead;
use App\Modules\MobileApp\Models\MobileCustomer;
use App\Modules\MobileApp\Services\DeviceRegistry;
use App\Modules\MobileApp\Services\EventCollector;
use App\Modules\MobileApp\Services\OtpService;
use App\Modules\MobileApp\Support\SaudiPhone;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Login / sign-up with the phone number: request a code, verify it, get a bearer token.
 * The same flow creates the account on first login (no passwords).
 */
class AuthController extends ApiBaseController
{
    public function sendCode(Request $request, OtpService $otp): ApiResponse
    {
        $phone = $this->phone($request);

        $result = $otp->send($phone, app()->getLocale());

        if (! $result['sent']) {
            return match ($result['reason'] ?? null) {
                'cooldown' => $this->respondError(__('mobile-app::messages.otp_cooldown'), 429),
                default => $this->respondError(__('mobile-app::messages.otp_failed'), 503),
            };
        }

        return $this->respondSuccess([
            'phone' => $phone,
            'expires_in' => $result['expires_in'],
            'resend_after' => OtpService::RESEND_SECONDS,
            'registered' => MobileCustomer::query()->where('phone', $phone)->exists(),
        ], __('mobile-app::messages.otp_sent'));
    }

    public function verify(Request $request, OtpService $otp, DeviceRegistry $devices, EventCollector $events): ApiResponse
    {
        $phone = $this->phone($request);
        $validated = $request->validate([
            'code' => ['required', 'string', 'regex:/^\d{4,6}$/'],
            'name' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:150'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $check = $otp->verify($phone, $validated['code']);

        if (! $check['valid']) {
            throw ValidationException::withMessages([
                'code' => __('mobile-app::messages.otp_'.($check['reason'] ?? 'invalid')),
            ]);
        }

        $customer = MobileCustomer::query()->firstOrNew(['phone' => $phone]);
        $isNew = ! $customer->exists;

        if (! $isNew && ! $customer->isActive()) {
            return $this->respondError(__('mobile-app::messages.account_blocked'), 403);
        }

        $customer->fill(array_filter([
            'name' => $customer->name ?: ($validated['name'] ?? null),
            'email' => $customer->email ?: ($validated['email'] ?? null),
            'locale' => $isNew ? app()->getLocale() : null,
        ]));
        $customer->lead_id ??= Lead::query()->where('client_phone', SaudiPhone::international($phone))->value('id');
        $customer->last_login_at = now();
        $customer->last_seen_at = now();
        $customer->save();

        $device = $devices->touch($request, $customer);
        $events->record($device, $customer, $isNew ? 'registered' : 'login');

        $token = $customer->createToken(Str::limit($validated['device_name'] ?? ($device?->model ?? 'mobile'), 100, ''), ['mobile-app']);

        return $this->respondSuccess([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'is_new' => $isNew,
            'customer' => AccountController::present($customer),
        ], __('mobile-app::messages.logged_in'));
    }

    public function logout(Request $request): ApiResponse
    {
        /** @var MobileCustomer $customer */
        $customer = $request->user();
        $customer->currentAccessToken()?->delete();

        return $this->respondSuccess(null, __('mobile-app::messages.logged_out'));
    }

    private function phone(Request $request): string
    {
        $request->validate(['phone' => ['required', 'string', 'max:20']]);

        $phone = SaudiPhone::normalize((string) $request->input('phone'));

        if (! $phone) {
            throw ValidationException::withMessages(['phone' => __('mobile-app::messages.invalid_phone')]);
        }

        return $phone;
    }
}
