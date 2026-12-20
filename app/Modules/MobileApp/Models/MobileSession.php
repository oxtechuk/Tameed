<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One use of the app, from opening it until 30 minutes in the background.
 */
class MobileSession extends Model
{
    protected $table = 'ma_sessions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'last_activity_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(MobileDevice::class, 'device_id');
    }
}
