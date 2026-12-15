<?php

declare(strict_types=1);

namespace App\Modules\VisitorTracking\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something a visitor did: page_view, car_view, call_click, whatsapp_click, lead_created,
 * booking_created, or any custom event sent with Sitekit.track().
 */
class TrackingEvent extends Model
{
    public const UPDATED_AT = null;

    /** Events written by the server (not accepted from the browser). */
    public const SERVER_TYPES = ['lead_created', 'booking_created', 'identified'];

    protected $table = 'vt_events';

    protected $guarded = ['id'];

    protected $casts = [
        'properties' => 'array',
    ];

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(TrackingVisitor::class, 'visitor_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(TrackingSession::class, 'session_id');
    }
}
