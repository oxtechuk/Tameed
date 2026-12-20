<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something a user did in the app: app_open, screen_view, car_view, search, banner_click, favorite_add,
 * call_click, whatsapp_click, share, or any custom snake_case event; plus server events (registered, booking_created).
 */
class MobileEvent extends Model
{
    public const UPDATED_AT = null;

    /** Events written by the server only (rejected when sent by the app). */
    public const SERVER_TYPES = ['registered', 'login', 'booking_created'];

    protected $table = 'ma_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'properties' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(MobileDevice::class, 'device_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(MobileSession::class, 'session_id');
    }
}
