<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Single row holding the mobile app configuration.
 */
class MobileSettingRecord extends Model
{
    protected $table = 'ma_settings';

    protected $fillable = ['data'];

    protected $casts = [
        'data' => 'array',
    ];
}
