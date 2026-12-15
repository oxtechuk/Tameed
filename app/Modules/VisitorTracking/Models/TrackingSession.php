<?php

declare(strict_types=1);

namespace App\Modules\VisitorTracking\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One visit (ends after 30 minutes without activity), with where it came from.
 */
class TrackingSession extends Model
{
    protected $table = 'vt_sessions';

    protected $guarded = ['id'];

    protected $casts = [
        'started_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'pageviews' => 'integer',
        'events_count' => 'integer',
        'duration_seconds' => 'integer',
    ];

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(TrackingVisitor::class, 'visitor_id');
    }
}
