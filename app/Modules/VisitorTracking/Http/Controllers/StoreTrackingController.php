<?php

declare(strict_types=1);

namespace App\Modules\VisitorTracking\Http\Controllers;

use App\Http\Api\Contracts\ApiResponse;
use App\Http\Controllers\Api\ApiBaseController;
use App\Modules\VisitorTracking\Models\TrackingConsent;
use App\Modules\VisitorTracking\Models\TrackingEvent;
use App\Modules\VisitorTracking\Models\TrackingVisitor;
use App\Modules\VisitorTracking\Services\EventCollector;
use App\Modules\VisitorTracking\Services\TrackingSettings;
use App\Modules\VisitorTracking\Support\UserAgent;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Public endpoints used by visitor-tracking.js (and the storefront SDK). No auth: every write
 * is scoped to the visitor id the browser holds, and nothing is ever read back.
 */
class StoreTrackingController extends ApiBaseController
{
    public const SCRIPTS = ['core.js', 'tracking.js'];

    public function config(Request $request, TrackingSettings $settings): ApiResponse
    {
        return $this->respondSuccess($settings->storefrontConfig($request->getBasePath()));
    }

    public function consent(Request $request, TrackingSettings $settings): ApiResponse
    {
        $validated = $request->validate([
            'visitor_id' => ['nullable', 'uuid'],
            'action' => ['required', Rule::in(TrackingConsent::ACTIONS)],
            'analytics' => ['required', 'boolean'],
            'marketing' => ['required', 'boolean'],
            'policy_version' => ['nullable', 'string', 'max:20'],
        ]);

        if ((new UserAgent((string) $request->userAgent()))->isBot()) {
            return $this->respondSuccess(['recorded' => false]);
        }

        $visitor = null;
        if (! empty($validated['visitor_id'])) {
            $consent = [
                'consent_analytics' => (bool) $validated['analytics'],
                'consent_marketing' => (bool) $validated['marketing'],
                'consent_at' => now(),
            ];

            // A visitor row is only created once analytics is allowed (no id is kept otherwise).
            $visitor = $validated['analytics']
                ? TrackingVisitor::query()->firstOrCreate(['uuid' => $validated['visitor_id']], ['first_seen_at' => now()])
                : TrackingVisitor::query()->where('uuid', $validated['visitor_id'])->first();
            $visitor?->forceFill($consent)->save();
        }

        TrackingConsent::query()->create([
            'visitor_id' => $visitor?->id,
            'action' => $validated['action'],
            'analytics' => (bool) $validated['analytics'],
            'marketing' => (bool) $validated['marketing'],
            'policy_version' => $validated['policy_version'] ?? (string) $settings->get('policy_version'),
            'ip_hash' => hash('sha256', (string) $request->ip()),
            'user_agent' => Str::limit((string) $request->userAgent(), 255, ''),
            'created_at' => now(),
        ]);

        return $this->respondSuccess(['recorded' => true]);
    }

    public function collect(Request $request, EventCollector $collector): ApiResponse
    {
        $validated = $request->validate([
            'visitor_id' => ['required', 'uuid'],
            'session_id' => ['required', 'uuid'],
            'sent_at' => ['nullable', 'integer'],
            'consent' => ['nullable', 'array'],
            'consent.analytics' => ['nullable', 'boolean'],
            'consent.marketing' => ['nullable', 'boolean'],
            'context' => ['nullable', 'array'],
            'context.landing' => ['nullable', 'string', 'max:1000'],
            'context.referrer' => ['nullable', 'string', 'max:1000'],
            'context.utm_source' => ['nullable', 'string', 'max:255'],
            'context.utm_medium' => ['nullable', 'string', 'max:255'],
            'context.utm_campaign' => ['nullable', 'string', 'max:255'],
            'context.utm_content' => ['nullable', 'string', 'max:255'],
            'context.utm_term' => ['nullable', 'string', 'max:255'],
            'context.click_id' => ['nullable', 'string', 'max:500'],
            'context.language' => ['nullable', 'string', 'max:20'],
            'events' => ['required', 'array', 'min:1', 'max:30'],
            'events.*.type' => ['required', 'string', 'regex:/^[a-z0-9_]{1,40}$/'],
            'events.*.name' => ['nullable', 'string', 'max:255'],
            'events.*.path' => ['nullable', 'string', 'max:1000'],
            'events.*.title' => ['nullable', 'string', 'max:500'],
            'events.*.properties' => ['nullable', 'array'],
            'events.*.ts' => ['nullable', 'integer'],
        ]);

        return $this->respondSuccess(['stored' => $collector->collect($request, $validated)]);
    }

    /**
     * Attach contact details the visitor typed (e.g. a newsletter or quick form that does not create a lead).
     */
    public function identify(Request $request): ApiResponse
    {
        $validated = $request->validate([
            'visitor_id' => ['required', 'uuid'],
            'name' => ['nullable', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
        ]);

        $visitor = TrackingVisitor::query()->where('uuid', $validated['visitor_id'])->where('consent_analytics', true)->first();
        if (! $visitor) {
            return $this->respondSuccess(['identified' => false]);
        }

        $traits = array_filter(['name' => $validated['name'] ?? null, 'phone' => $validated['phone'] ?? null, 'email' => $validated['email'] ?? null]);
        $visitor->forceFill($traits)->save();

        TrackingEvent::query()->create([
            'visitor_id' => $visitor->id,
            'type' => 'identified',
            'name' => $traits['name'] ?? $traits['phone'] ?? $traits['email'] ?? null,
            'created_at' => now(),
        ]);

        return $this->respondSuccess(['identified' => true]);
    }

    /**
     * The storefront scripts, served from the module folder (no build step, no public/ copy).
     */
    public function script(Request $request, string $file): BinaryFileResponse
    {
        abort_unless(in_array($file, self::SCRIPTS, true), 404);

        $maxAge = $request->has('v') ? 31536000 : 3600;

        return response()->file(dirname(__DIR__, 2).'/resources/js/'.$file, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => "public, max-age={$maxAge}".($request->has('v') ? ', immutable' : ''),
        ]);
    }
}
