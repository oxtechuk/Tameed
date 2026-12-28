<?php

declare(strict_types=1);

namespace App\Modules\Agency\Models;

use App\Models\Car;
use Database\Factories\AgencyFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Agency extends Model
{
    /** @use HasFactory<AgencyFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = ['name', 'phone', 'notes'];

    public function cars(): BelongsToMany
    {
        return $this->belongsToMany(Car::class, 'agency_car')
            ->withPivot('quantity')
            ->withTimestamps();
    }

    /**
     * Add the number of distinct cars and the total units held by each agency.
     */
    public function scopeWithCarTotals(Builder $query): void
    {
        $query->withCount('cars')->withSum('cars as cars_quantity', 'agency_car.quantity');
    }

    protected static function newFactory(): AgencyFactory
    {
        return AgencyFactory::new();
    }
}
