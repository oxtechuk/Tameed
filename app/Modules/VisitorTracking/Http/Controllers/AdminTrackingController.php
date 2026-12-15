<?php

declare(strict_types=1);

namespace App\Modules\VisitorTracking\Http\Controllers;

use App\Http\Api\Contracts\ApiResponse;
use App\Http\Controllers\Api\ApiBaseController;
use App\Models\Employee;
use App\Models\Lead;
use App\Modules\VisitorTracking\Models\TrackingEvent;
use App\Modules\VisitorTracking\Models\TrackingSession;
use App\Modules\VisitorTracking\Models\TrackingVisitor;
use App\Modules\VisitorTracking\Services\TrackingSettings;
use App\Modules\VisitorTracking\Services\VisitorStats;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Admin dashboard: settings (admins), statistics and visitors (admins + "manage-module-visitor-tracking"),
 * and a lead's journey (whoever may view that lead).
 */
class AdminTrackingController extends ApiBaseController
{
    public function settings(Request $request, TrackingSettings $settings): ApiResponse
    {
        $this->authorizeAdmin($request);

        return $this->respondSuccess($this->settingsPayload($request, $settings));
    }

    public function updateSettings(Request $request, TrackingSettings $settings): ApiResponse
    {
        $this->authorizeAdmin($request);

        $text = ['nullable', 'string', 'max:500'];
        $textRules = [];
        foreach (['ar', 'en'] as $locale) {
            foreach (array_keys(TrackingSettings::defaults()['banner']['ar']) as $field) {
                $textRules["settings.banner.{$locale}.{$field}"] = $text;
            }
        }

        $validated = $request->validate([
            'settings' => ['required', 'array'],
            'settings.enabled' => ['sometimes', 'boolean'],
            'settings.consent_mode' => ['sometimes', Rule::in(TrackingSettings::MODES)],
            'settings.policy_version' => ['sometimes', 'string', 'max:20'],
            'settings.banner' => ['sometimes', 'array'],
            'settings.banner.position' => ['sometimes', Rule::in(TrackingSettings::POSITIONS)],
            'settings.banner.primary_color' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'settings.banner.show_reopen_button' => ['sometimes', 'boolean'],
            'settings.banner.policy_url' => ['sometimes', 'nullable', 'string', 'max:255'],
            'settings.tracking' => ['sometimes', 'array'],
            'settings.tracking.page_views' => ['sometimes', 'boolean'],
            'settings.tracking.clicks' => ['sometimes', 'boolean'],
            'settings.tracking.exclude_paths' => ['sometimes', 'array', 'max:30'],
            'settings.tracking.exclude_paths.*' => ['string', 'max:200'],
            'settings.retention_days' => ['sometimes', 'integer', 'min:7', 'max:1095'],
            ...$textRules,
        ]);

        $settings->update($validated['settings']);

        return $this->respondSuccess($this->settingsPayload($request, $settings->fresh()), 'Settings saved');
    }

    public function stats(Request $request, VisitorStats $stats): ApiResponse
    {
        $this->authorizeViewer($request);
        [$from, $to] = $this->range($request);

        return $this->respondSuccess($stats->overview($from, $to));
    }

    public function visitors(Request $request): ApiResponse
    {
        $this->authorizeViewer($request);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'identified' => ['nullable', 'boolean'],
            'channel' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $visitors = TrackingVisitor::query()
            ->with('lead:id,client_name,client_phone,status')
            ->when($validated['search'] ?? null, function (Builder $query, string $search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('phone', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('uuid', $search)
                        ->orWhereHas('lead', fn (Builder $lead) => $lead->where('client_name', 'like', "%{$search}%")->orWhere('client_phone', 'like', "%{$search}%"));
                });
            })
            ->when($request->boolean('identified'), fn (Builder $query) => $query->whereNotNull('lead_id'))
            ->when($validated['channel'] ?? null, fn (Builder $query, string $channel) => $query->where(fn (Builder $q) => $q->where('first_channel', $channel)->orWhere('last_channel', $channel)))
            ->orderByDesc('last_seen_at')
            ->paginate((int) ($validated['per_page'] ?? 20));

        $visitors->setCollection($visitors->getCollection()->map(fn (TrackingVisitor $visitor) => $this->presentVisitor($visitor)));

        return $this->respondPaginated($visitors, 'Visitors retrieved');
    }

    public function visitor(Request $request, TrackingVisitor $visitor): ApiResponse
    {
        $this->authorizeViewer($request);

        return $this->respondSuccess($this->journey(collect([$visitor->load('lead:id,client_name,client_phone,status')])));
    }

    /**
     * Everything the lead did on the site, across every browser linked to it.
     */
    public function leadJourney(Lead $lead): ApiResponse
    {
        Gate::authorize('view', $lead);

        $visitors = TrackingVisitor::query()->where('lead_id', $lead->id)->with('lead:id,client_name,client_phone,status')->get();

        return $this->respondSuccess($this->journey($visitors));
    }

    /**
     * @param  Collection<int, TrackingVisitor>  $visitors
     * @return array<string, mixed>
     */
    private function journey($visitors): array
    {
        $ids = $visitors->pluck('id');

        $sessions = TrackingSession::query()->whereIn('visitor_id', $ids)->latest('started_at')->limit(50)->get();
        $events = TrackingEvent::query()->whereIn('visitor_id', $ids)->orderByDesc('id')->limit(300)->get()->reverse()->values();

        return [
            'visitors' => $visitors->map(fn (TrackingVisitor $visitor) => $this->presentVisitor($visitor))->values()->all(),
            'sessions' => $sessions->map(fn (TrackingSession $session) => [
                'id' => $session->id,
                'channel' => $session->channel,
                'utm_source' => $session->utm_source,
                'utm_medium' => $session->utm_medium,
                'utm_campaign' => $session->utm_campaign,
                'referrer' => $session->referrer,
                'landing_page' => $session->landing_page,
                'exit_page' => $session->exit_page,
                'device' => $session->device,
                'pageviews' => $session->pageviews,
                'events_count' => $session->events_count,
                'duration_seconds' => $session->duration_seconds,
                'started_at' => $session->started_at?->toIso8601String(),
            ])->all(),
            'events' => $events->map(fn (TrackingEvent $event) => [
                'id' => $event->id,
                'session_id' => $event->session_id,
                'type' => $event->type,
                'name' => $event->name,
                'path' => $event->path,
                'title' => $event->title,
                'properties' => $event->properties,
                'created_at' => $event->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentVisitor(TrackingVisitor $visitor): array
    {
        return [
            'id' => $visitor->id,
            'uuid' => $visitor->uuid,
            'name' => $visitor->name,
            'phone' => $visitor->phone,
            'email' => $visitor->email,
            'lead' => $visitor->lead ? [
                'id' => $visitor->lead->id,
                'client_name' => $visitor->lead->client_name,
                'client_phone' => $visitor->lead->client_phone,
                'status' => $visitor->lead->status,
            ] : null,
            'first_channel' => $visitor->first_channel,
            'last_channel' => $visitor->last_channel,
            'first_utm_campaign' => $visitor->first_utm_campaign,
            'landing_page' => $visitor->landing_page,
            'device' => $visitor->device,
            'browser' => $visitor->browser,
            'os' => $visitor->os,
            'country' => $visitor->country,
            'consent' => ['analytics' => $visitor->consent_analytics, 'marketing' => $visitor->consent_marketing],
            'sessions_count' => $visitor->sessions_count,
            'pageviews_count' => $visitor->pageviews_count,
            'events_count' => $visitor->events_count,
            'first_seen_at' => $visitor->first_seen_at?->toIso8601String(),
            'last_seen_at' => $visitor->last_seen_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsPayload(Request $request, TrackingSettings $settings): array
    {
        $base = rtrim($request->getSchemeAndHttpHost().$request->getBasePath(), '/').'/api/v1/store/tracking';

        return [
            'settings' => $settings->all(),
            'modes' => TrackingSettings::MODES,
            'positions' => TrackingSettings::POSITIONS,
            'integration' => [
                'config_url' => "{$base}/config",
                'core_script' => "{$base}/core.js",
                'tracking_script' => "{$base}/tracking.js",
            ],
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function range(Request $request): array
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $to = isset($validated['to']) ? Carbon::parse($validated['to'])->endOfDay() : now()->endOfDay();
        $from = isset($validated['from']) ? Carbon::parse($validated['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        return [$from, $to];
    }

    private function authorizeAdmin(Request $request): Employee
    {
        /** @var Employee|null $employee */
        $employee = $request->user('employee');

        if (! $employee || ! $employee->isAdmin()) {
            abort(403, 'Unauthorized. Admin access required.');
        }

        return $employee;
    }

    private function authorizeViewer(Request $request): void
    {
        /** @var Employee|null $employee */
        $employee = $request->user('employee');

        $allowed = $employee && ($employee->isAdmin() || rescue(
            fn () => $employee->hasPermissionTo('manage-module-visitor-tracking', 'employee'),
            false,
            false,
        ));

        abort_unless($allowed, 403, 'Unauthorized.');
    }
}
