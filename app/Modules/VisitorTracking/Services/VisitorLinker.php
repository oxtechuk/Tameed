<?php

declare(strict_types=1);

namespace App\Modules\VisitorTracking\Services;

use App\Models\Booking;
use App\Models\Lead;
use App\Modules\VisitorTracking\Models\TrackingEvent;
use App\Modules\VisitorTracking\Models\TrackingVisitor;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/**
 * Links the browser that submitted a storefront form to the CRM lead it created, so the
 * sales team sees the customer's whole journey (source, pages, cars viewed) on the lead.
 *
 * The visitor is read from the "sk_vid" cookie (sent automatically, same origin) or the
 * X-Sitekit-Visitor header (storefronts on another origin), and only on store API requests:
 * a lead typed in the admin must never be linked to the employee's own browser.
 */
class VisitorLinker
{
    public const HEADER = 'X-Sitekit-Visitor';

    public const COOKIE = 'sk_vid';

    public function visitorFromRequest(?Request $request): ?TrackingVisitor
    {
        if (! $request || ! $request->is('api/v1/store/*', 'api/store/*')) {
            return null;
        }

        $uuid = $request->header(self::HEADER) ?: $request->cookies->get(self::COOKIE);

        if (! is_string($uuid) || ! Str::isUuid($uuid)) {
            return null;
        }

        return TrackingVisitor::query()->where('uuid', $uuid)->first();
    }

    public function leadCreated(Lead $lead): void
    {
        $this->safely(function () use ($lead): void {
            $visitor = $this->visitorFromRequest(request());
            if (! $visitor) {
                return;
            }

            $this->link($visitor, $lead);
            $this->record($visitor, 'lead_created', (string) $lead->client_name, ['lead_id' => $lead->id]);
        });
    }

    public function bookingCreated(Booking $booking): void
    {
        $this->safely(function () use ($booking): void {
            $visitor = $this->visitorFromRequest(request());
            if (! $visitor) {
                return;
            }

            // A returning customer already has a lead: no "lead created" event, so link it here.
            if (! $visitor->lead_id && $booking->client_phone) {
                $lead = Lead::query()->where('client_phone', $booking->client_phone)->first();
                if ($lead) {
                    $this->link($visitor, $lead);
                }
            }

            $this->record($visitor, 'booking_created', (string) $booking->client_name, [
                'booking_id' => $booking->id,
                'car_id' => $booking->car_id,
            ]);
        });
    }

    private function link(TrackingVisitor $visitor, Lead $lead): void
    {
        $visitor->forceFill([
            'lead_id' => $visitor->lead_id ?? $lead->id,
            'name' => $visitor->name ?? Str::limit((string) $lead->client_name, 150, ''),
            'phone' => $visitor->phone ?? Str::limit((string) $lead->client_phone, 30, ''),
            'email' => $visitor->email ?? ($lead->client_email ? Str::limit((string) $lead->client_email, 150, '') : null),
        ])->save();
    }

    /**
     * @param  array<string, scalar|null>  $properties
     */
    private function record(TrackingVisitor $visitor, string $type, string $name, array $properties): void
    {
        $session = $visitor->sessions()->latest('started_at')->first();

        TrackingEvent::query()->create([
            'visitor_id' => $visitor->id,
            'session_id' => $session?->id,
            'type' => $type,
            'name' => Str::limit($name, 150, ''),
            'path' => $session?->exit_page,
            'properties' => $properties,
            'created_at' => now(),
        ]);

        $visitor->increment('events_count');
    }

    /**
     * Tracking must never break saving a lead or a booking.
     */
    private function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
