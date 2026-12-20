<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An app install, identified by a UUID the app generates once and keeps (X-Device-Id header).
 */
class MobileDevice extends Model
{
    public const PLATFORMS = ['ios', 'android', 'web'];

    protected $table = 'ma_devices';

    protected $guarded = ['id'];

    protected $hidden = ['push_token'];

    protected function casts(): array
    {
        return [
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(MobileCustomer::class, 'customer_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(MobileSession::class, 'device_id');
    }
}
