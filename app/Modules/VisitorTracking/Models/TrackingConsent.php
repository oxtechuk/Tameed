<?php

declare(strict_types=1);

namespace App\Modules\VisitorTracking\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Consent log: one row per decision taken on the cookie banner.
 */
class TrackingConsent extends Model
{
    public const UPDATED_AT = null;

    public const ACTIONS = ['accept_all', 'reject_all', 'custom'];

    protected $table = 'vt_consents';

    protected $guarded = ['id'];

    protected $casts = [
        'analytics' => 'boolean',
        'marketing' => 'boolean',
    ];

    public function visitor(): BelongsTo
    {
        return $this->belongsTo(TrackingVisitor::class, 'visitor_id');
    }
}
