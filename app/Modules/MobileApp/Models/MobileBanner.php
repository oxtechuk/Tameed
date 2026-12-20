<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Models;

use App\Casts\AsImageUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A slider image or banner in the app, with where a tap leads (car, brand, offer, link, app screen...).
 */
class MobileBanner extends Model
{
    public const TYPES = ['slider', 'banner'];

    public const PLACEMENTS = ['home', 'home_middle', 'home_bottom', 'cars', 'offers', 'car_details'];

    public const ACTIONS = ['none', 'car', 'brand', 'offer', 'category', 'search', 'screen', 'url'];

    protected $table = 'ma_banners';

    protected $guarded = ['id', 'views_count', 'clicks_count'];

    protected function casts(): array
    {
        return [
            'title' => 'array',
            'subtitle' => 'array',
            'image' => AsImageUrl::class,
            'image_en' => AsImageUrl::class,
            'is_active' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /**
     * Active and inside its schedule.
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()));
    }

    /**
     * What the app receives (texts in the request language).
     *
     * @return array<string, mixed>
     */
    public function toAppArray(string $locale): array
    {
        $fallback = $locale === 'ar' ? 'en' : 'ar';

        return [
            'id' => $this->id,
            'type' => $this->type,
            'placement' => $this->placement,
            'title' => $this->title[$locale] ?? $this->title[$fallback] ?? null,
            'subtitle' => $this->subtitle[$locale] ?? $this->subtitle[$fallback] ?? null,
            'image' => $locale === 'en' && $this->image_en ? $this->image_en : $this->image,
            'action' => ['type' => $this->action_type, 'value' => $this->action_value],
        ];
    }

    /**
     * Raw storage paths (for deleting replaced files).
     */
    public function rawImagePaths(): array
    {
        return array_values(array_filter([$this->getRawOriginal('image'), $this->getRawOriginal('image_en')]));
    }
}
