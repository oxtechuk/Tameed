<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Services;

use App\Http\Resources\Store\BrandResource;
use App\Http\Resources\Store\CarMiniResource;
use App\Models\Brand;
use App\Models\Car;
use App\Modules\MobileApp\Models\MobileBanner;
use App\Modules\MobileApp\Models\MobileFeaturedCar;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The app's home screen: sliders, banners, brands and the admin-picked car sections,
 * in the order chosen in the settings. Cached per language for 10 minutes and flushed
 * when banners, featured cars or settings change.
 */
class HomeBuilder
{
    public const TTL = 600;

    private const VERSION_KEY = 'mobile-app.home.version';

    public function __construct(private readonly MobileSettings $settings) {}

    /**
     * @return array<string, mixed>
     */
    public function home(string $locale): array
    {
        $version = (int) Cache::get(self::VERSION_KEY, 1);

        return Cache::remember("mobile-app.home.{$version}.{$locale}", self::TTL, fn () => $this->build($locale));
    }

    public static function flush(): void
    {
        Cache::forever(self::VERSION_KEY, (int) Cache::get(self::VERSION_KEY, 1) + 1);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function banners(string $locale, ?string $placement = null, ?string $type = null): array
    {
        return MobileBanner::query()->live()
            ->when($placement, fn ($q, $value) => $q->where('placement', $value))
            ->when($type, fn ($q, $value) => $q->where('type', $value))
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            ->map(fn (MobileBanner $banner) => $banner->toAppArray($locale))
            ->all();
    }

    /**
     * Cars of one section, in the admin's order (inactive cars are skipped).
     *
     * @return list<array<string, mixed>>
     */
    public function sectionCars(string $section, int $limit = 20): array
    {
        $ids = MobileFeaturedCar::query()->where('section', $section)->orderBy('sort_order')->orderBy('id')->limit($limit)->pluck('car_id');

        if ($ids->isEmpty()) {
            return [];
        }

        $cars = Car::query()->whereIn('id', $ids)->where('is_active', true)->with(['brand', 'category'])->get()->keyBy('id');

        return $ids->map(fn (int $id) => $cars->get($id))->filter()->values()
            ->map(fn (Car $car) => (new CarMiniResource($car))->resolve())
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function build(string $locale): array
    {
        $titles = (array) $this->settings->get('home.section_titles', []);
        $fallback = $locale === 'ar' ? 'en' : 'ar';
        $allBanners = collect($this->banners($locale));

        $blocks = collect((array) $this->settings->get('home.blocks', MobileSettings::HOME_BLOCKS))
            ->filter(fn ($block) => in_array($block, MobileSettings::HOME_BLOCKS, true))
            ->unique()
            ->map(fn (string $block) => match (true) {
                $block === 'slider' => ['key' => 'slider', 'type' => 'slider', 'items' => $this->placed($allBanners, 'slider', 'home')],
                $block === 'banners' => ['key' => 'banners', 'type' => 'banners', 'items' => $this->placed($allBanners, 'banner', 'home_middle')],
                $block === 'home_bottom' => ['key' => 'home_bottom', 'type' => 'banners', 'items' => $this->placed($allBanners, 'banner', 'home_bottom')],
                $block === 'brands' => ['key' => 'brands', 'type' => 'brands', 'items' => $this->brands()],
                default => [
                    'key' => $block,
                    'type' => 'cars',
                    'title' => $titles[$block][$locale] ?? $titles[$block][$fallback] ?? null,
                    'items' => $this->sectionCars($block),
                ],
            })
            ->filter(fn (array $block) => $block['items'] !== [])
            ->values()
            ->all();

        return [
            'blocks' => $blocks,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $banners
     * @return list<array<string, mixed>>
     */
    private function placed(Collection $banners, string $type, string $placement): array
    {
        return $banners->where('type', $type)->where('placement', $placement)->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function brands(): array
    {
        $brands = Brand::query()->where('is_active', true)->whereHas('cars', fn ($q) => $q->where('is_active', true))->get();

        return BrandResource::collection($brands)->resolve();
    }
}
