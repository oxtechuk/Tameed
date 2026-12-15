<?php

declare(strict_types=1);

namespace App\Modules\VisitorTracking\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Single row holding the visitor tracking configuration.
 */
class TrackingSettingRecord extends Model
{
    protected $table = 'vt_settings';

    protected $fillable = ['data'];

    protected $casts = [
        'data' => 'array',
    ];
}
