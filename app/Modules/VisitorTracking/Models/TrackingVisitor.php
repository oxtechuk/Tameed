<?php

declare(strict_types=1);

namespace App\Modules\VisitorTracking\Models;

use App\Models\Lead;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A browser on the storefront, known by its first-party "sk_vid" cookie.
 * Linked to a CRM lead once that browser submits a form.
 */
class TrackingVisitor extends Model
{
    protected $table = 'vt_visitors';

    protected $guarded = ['id'];

    protected $casts = [
        'consent_analytics' => 'boolean',
        'consent_marketing' => 'boolean',
        'consent_at' => 'datetime',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'sessions_count' => 'integer',
        'pageviews_count' => 'integer',
        'events_count' => 'integer',
    ];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(TrackingSession::class, 'visitor_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(TrackingEvent::class, 'visitor_id');
    }
}
