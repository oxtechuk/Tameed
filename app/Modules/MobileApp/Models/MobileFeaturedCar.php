<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Models;

use App\Models\Car;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A car the admin placed in one of the app's home sections, in the chosen order.
 */
class MobileFeaturedCar extends Model
{
    public const SECTIONS = ['featured', 'new_arrivals', 'best_deals'];

    protected $table = 'ma_featured_cars';

    protected $fillable = ['section', 'car_id', 'sort_order'];

    public function car(): BelongsTo
    {
        return $this->belongsTo(Car::class);
    }
}
