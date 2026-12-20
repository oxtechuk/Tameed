<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Http\Controllers;

use App\Http\Api\Contracts\ApiResponse;
use App\Http\Controllers\Api\ApiBaseController;
use App\Models\Booking;
use App\Models\Car;
use App\Models\Employee;
use App\Modules\MobileApp\Models\MobileBanner;
use App\Modules\MobileApp\Models\MobileCustomer;
use App\Modules\MobileApp\Models\MobileEvent;
use App\Modules\MobileApp\Models\MobileFeaturedCar;
use App\Modules\MobileApp\Services\HomeBuilder;
use App\Modules\MobileApp\Services\MobileSettings;
use App\Modules\MobileApp\Services\MobileStats;
use App\Modules\MobileApp\Support\SaudiPhone;
use App\Services\ImageOptimizerService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin dashboard of the mobile app: settings (admins), analytics, customers, banners/sliders and
 * featured cars (admins + "manage-module-mobile-app").
 */
class AdminMobileController extends ApiBaseController
{
    /* ------------------------------------------------------------------ Settings */

    public function settings(Request $request, MobileSettings $settings): ApiResponse
    {
        $this->authorizeAdmin($request);

        return $this->respondSuccess($this->settingsPayload($request, $settings));
    }

    public function updateSettings(Request $request, MobileSettings $settings): ApiResponse
    {
        $this->authorizeAdmin($request);

        $version = ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^\d+(\.\d+){0,3}$/'];
        $text = ['sometimes', 'nullable', 'string', 'max:500'];

        $validated = $request->validate([
            'settings' => ['required', 'array'],
            'settings.app_name.ar' => ['sometimes', 'nullable', 'string', 'max:100'],
            'settings.app_name.en' => ['sometimes', 'nullable', 'string', 'max:100'],
            'settings.primary_color' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'settings.versions.ios.min_version' => $version,
            'settings.versions.ios.latest_version' => $version,
            'settings.versions.ios.store_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'settings.versions.android.min_version' => $version,
            'settings.versions.android.latest_version' => $version,
            'settings.versions.android.store_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'settings.maintenance.enabled' => ['sometimes', 'boolean'],
            'settings.maintenance.message.ar' => $text,
            'settings.maintenance.message.en' => $text,
            'settings.auth.guest_browsing' => ['sometimes', 'boolean'],
            'settings.auth.otp_channel' => ['sometimes', Rule::in(MobileSettings::OTP_CHANNELS)],
            'settings.auth.otp_length' => ['sometimes', 'integer', 'min:4', 'max:6'],
            'settings.auth.review_phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'settings.auth.review_code' => ['sometimes', 'nullable', 'string', 'regex:/^\d{4,6}$/'],
            'settings.contact.phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'settings.contact.whatsapp' => ['sometimes', 'nullable', 'string', 'max:30'],
            'settings.contact.email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'settings.home.blocks' => ['sometimes', 'array'],
            'settings.home.blocks.*' => ['string', Rule::in(MobileSettings::HOME_BLOCKS)],
            'settings.home.section_titles' => ['sometimes', 'array'],
            'settings.home.section_titles.*.ar' => ['nullable', 'string', 'max:100'],
            'settings.home.section_titles.*.en' => ['nullable', 'string', 'max:100'],
            'settings.retention_days' => ['sometimes', 'integer', 'min:30', 'max:1825'],
        ]);

        $values = $validated['settings'];

        if (filled(data_get($values, 'auth.review_phone'))) {
            $phone = SaudiPhone::normalize((string) data_get($values, 'auth.review_phone'));
            if (! $phone) {
                throw ValidationException::withMessages(['settings.auth.review_phone' => __('mobile-app::messages.invalid_phone')]);
            }
            data_set($values, 'auth.review_phone', $phone);
        }

        if (isset($values['home']['section_titles'])) {
            $values['home']['section_titles'] = array_intersect_key($values['home']['section_titles'], array_flip(MobileFeaturedCar::SECTIONS));
        }

        $settings->update($values);

        return $this->respondSuccess($this->settingsPayload($request, $settings->fresh()), 'Settings saved');
    }

    /* ------------------------------------------------------------------ Analytics */

    public function stats(Request $request, MobileStats $stats): ApiResponse
    {
        $this->authorizeViewer($request);
        [$from, $to] = $this->range($request);

        return $this->respondSuccess($stats->overview($from, $to));
    }

    /* ------------------------------------------------------------------ Customers */

    public function customers(Request $request): ApiResponse
    {
        $this->authorizeViewer($request);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in([MobileCustomer::STATUS_ACTIVE, MobileCustomer::STATUS_BLOCKED])],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $customers = MobileCustomer::query()
            ->withCount(['devices', 'sessions', 'favoriteCars as favorites_count'])
            ->addSelect(['platform' => DB::table('ma_devices')->select('platform')->whereColumn('ma_devices.customer_id', 'ma_customers.id')->orderByDesc('last_seen_at')->limit(1)])
            ->when($validated['search'] ?? null, function (Builder $query, string $search): void {
                $query->where(fn (Builder $q) => $q->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
            })
            ->when($validated['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->latest('id')
            ->paginate((int) ($validated['per_page'] ?? 20));

        // Requests per customer for this page (the CRM stores phones as 9665xxxxxxxx).
        $bookingCounts = Booking::query()
            ->whereIn('client_phone', $customers->getCollection()->map(fn (MobileCustomer $customer) => $customer->crmPhone()))
            ->toBase()
            ->selectRaw('client_phone, count(*) as total')
            ->groupBy('client_phone')
            ->pluck('total', 'client_phone');

        $customers->setCollection($customers->getCollection()->map(fn (MobileCustomer $customer) => [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'email' => $customer->email,
            'status' => $customer->status,
            'lead_id' => $customer->lead_id,
            'platform' => $customer->getAttribute('platform'),
            'devices_count' => (int) $customer->devices_count,
            'sessions_count' => (int) $customer->sessions_count,
            'favorites_count' => (int) $customer->favorites_count,
            'bookings_count' => (int) ($bookingCounts[$customer->crmPhone()] ?? 0),
            'last_seen_at' => $customer->last_seen_at?->toIso8601String(),
            'created_at' => $customer->created_at?->toIso8601String(),
        ]));

        return $this->respondPaginated($customers, 'Customers retrieved');
    }

    /**
     * Full profile: devices, favorites, requests and the latest activity in the app.
     */
    public function customer(Request $request, MobileCustomer $customer): ApiResponse
    {
        $this->authorizeViewer($request);

        $customer->load(['devices' => fn ($q) => $q->latest('last_seen_at'), 'favoriteCars:id,name,slug', 'lead:id,client_name,client_phone,status']);

        $sessions = $customer->sessions()->toBase()
            ->selectRaw('count(*) as sessions, coalesce(sum(duration_seconds), 0) as duration, coalesce(sum(screens), 0) as screens')
            ->first();

        $events = MobileEvent::query()->where('customer_id', $customer->id)->orderByDesc('id')->limit(150)->get();
        $carNames = Car::query()->whereIn('id', $events->pluck('car_id')->filter()->unique())->get(['id', 'name'])->mapWithKeys(fn (Car $car) => [$car->id => (string) $car->name]);

        $bookings = Booking::query()->where('client_phone', $customer->crmPhone())->with('car:id,name')->latest()->limit(20)->get();

        return $this->respondSuccess([
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
                'email' => $customer->email,
                'locale' => $customer->locale,
                'status' => $customer->status,
                'lead' => $customer->lead?->only(['id', 'client_name', 'client_phone', 'status']),
                'last_login_at' => $customer->last_login_at?->toIso8601String(),
                'last_seen_at' => $customer->last_seen_at?->toIso8601String(),
                'created_at' => $customer->created_at?->toIso8601String(),
            ],
            'totals' => [
                'sessions' => (int) ($sessions->sessions ?? 0),
                'duration_seconds' => (int) ($sessions->duration ?? 0),
                'screens' => (int) ($sessions->screens ?? 0),
                'favorites' => $customer->favoriteCars->count(),
                'bookings' => $bookings->count(),
            ],
            'devices' => $customer->devices->map(fn ($device) => [
                'id' => $device->id,
                'platform' => $device->platform,
                'model' => $device->model,
                'os_version' => $device->os_version,
                'app_version' => $device->app_version,
                'push_enabled' => filled($device->push_token),
                'last_seen_at' => $device->last_seen_at?->toIso8601String(),
            ])->values(),
            'favorites' => $customer->favoriteCars->map(fn (Car $car) => ['id' => $car->id, 'name' => (string) $car->name, 'slug' => $car->slug])->values(),
            'bookings' => $bookings->map(fn (Booking $booking) => [
                'id' => $booking->id,
                'car' => $booking->car ? (string) $booking->car->name : null,
                'status' => $booking->status,
                'status_label' => $booking->status_label,
                'created_at' => $booking->created_at?->toIso8601String(),
            ])->values(),
            'events' => $events->map(fn (MobileEvent $event) => [
                'id' => $event->id,
                'type' => $event->type,
                'name' => $event->name,
                'screen' => $event->screen,
                'car' => $event->car_id ? ($carNames[$event->car_id] ?? '#'.$event->car_id) : null,
                'created_at' => $event->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    public function updateCustomer(Request $request, MobileCustomer $customer): ApiResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['required', Rule::in([MobileCustomer::STATUS_ACTIVE, MobileCustomer::STATUS_BLOCKED])],
        ]);

        $customer->forceFill($validated)->save();

        // A blocked customer is logged out of every device.
        if ($validated['status'] === MobileCustomer::STATUS_BLOCKED) {
            $customer->tokens()->delete();
        }

        return $this->respondSuccess(['id' => $customer->id, 'status' => $customer->status], 'Customer updated');
    }

    /* ------------------------------------------------------------------ Banners & sliders */

    public function banners(Request $request): ApiResponse
    {
        $this->authorizeViewer($request);

        $validated = $request->validate([
            'type' => ['nullable', Rule::in(MobileBanner::TYPES)],
            'placement' => ['nullable', Rule::in(MobileBanner::PLACEMENTS)],
        ]);

        $banners = MobileBanner::query()
            ->when($validated['type'] ?? null, fn (Builder $q, string $type) => $q->where('type', $type))
            ->when($validated['placement'] ?? null, fn (Builder $q, string $placement) => $q->where('placement', $placement))
            ->orderBy('type')->orderBy('placement')->orderBy('sort_order')->orderBy('id')
            ->get();

        return $this->respondSuccess([
            'banners' => $banners->map(fn (MobileBanner $banner) => $this->presentBanner($banner))->values(),
            'types' => MobileBanner::TYPES,
            'placements' => MobileBanner::PLACEMENTS,
            'actions' => MobileBanner::ACTIONS,
        ]);
    }

    public function storeBanner(Request $request, ImageOptimizerService $images): ApiResponse
    {
        $this->authorizeViewer($request);

        $data = $this->validateBanner($request, true);
        $data['image'] = $images->storeAndOptimize($request->file('image'), 'mobile-app/banners', ['maxWidth' => 1600]);
        if ($request->hasFile('image_en')) {
            $data['image_en'] = $images->storeAndOptimize($request->file('image_en'), 'mobile-app/banners', ['maxWidth' => 1600]);
        }
        $data['sort_order'] ??= (int) MobileBanner::query()->where('type', $data['type'])->where('placement', $data['placement'])->max('sort_order') + 1;

        $banner = MobileBanner::query()->create($data);
        HomeBuilder::flush();

        return $this->respondCreated($this->presentBanner($banner), 'Banner created');
    }

    /**
     * Update (multipart POST with _method=PUT works too, for image uploads).
     */
    public function updateBanner(Request $request, MobileBanner $banner, ImageOptimizerService $images): ApiResponse
    {
        $this->authorizeViewer($request);

        $data = $this->validateBanner($request, false);
        $oldPaths = [];

        if ($request->hasFile('image')) {
            $oldPaths[] = $banner->getRawOriginal('image');
            $data['image'] = $images->storeAndOptimize($request->file('image'), 'mobile-app/banners', ['maxWidth' => 1600]);
        }
        if ($request->hasFile('image_en')) {
            $oldPaths[] = $banner->getRawOriginal('image_en');
            $data['image_en'] = $images->storeAndOptimize($request->file('image_en'), 'mobile-app/banners', ['maxWidth' => 1600]);
        } elseif ($request->boolean('remove_image_en')) {
            $oldPaths[] = $banner->getRawOriginal('image_en');
            $data['image_en'] = null;
        }

        $banner->fill($data)->save();
        $this->deleteImages(array_filter($oldPaths));
        HomeBuilder::flush();

        return $this->respondSuccess($this->presentBanner($banner->fresh()), 'Banner updated');
    }

    public function destroyBanner(Request $request, MobileBanner $banner): ApiResponse
    {
        $this->authorizeViewer($request);

        $paths = $banner->rawImagePaths();
        $banner->delete();
        $this->deleteImages($paths);
        HomeBuilder::flush();

        return $this->respondDeleted('Banner deleted');
    }

    /**
     * Drag & drop order: ids in the new order.
     */
    public function reorderBanners(Request $request): ApiResponse
    {
        $this->authorizeViewer($request);

        $validated = $request->validate([
            'ids' => ['required', 'array', 'max:200'],
            'ids.*' => ['integer', 'distinct', 'exists:ma_banners,id'],
        ]);

        DB::transaction(function () use ($validated): void {
            foreach ($validated['ids'] as $index => $id) {
                MobileBanner::query()->whereKey($id)->update(['sort_order' => $index + 1]);
            }
        });
        HomeBuilder::flush();

        return $this->respondSuccess(null, 'Order saved');
    }

    /* ------------------------------------------------------------------ Featured cars */

    public function featured(Request $request): ApiResponse
    {
        $this->authorizeViewer($request);

        $rows = MobileFeaturedCar::query()->with(['car' => fn ($q) => $q->with('brand:id,name')])->orderBy('sort_order')->orderBy('id')->get();

        $sections = collect(MobileFeaturedCar::SECTIONS)->mapWithKeys(fn (string $section) => [
            $section => $rows->where('section', $section)->filter(fn (MobileFeaturedCar $row) => $row->car)->map(fn (MobileFeaturedCar $row) => $this->presentCar($row->car))->values(),
        ]);

        return $this->respondSuccess(['sections' => $sections, 'section_keys' => MobileFeaturedCar::SECTIONS]);
    }

    /**
     * Replace one section's cars (in the given order).
     */
    public function updateFeatured(Request $request, string $section): ApiResponse
    {
        $this->authorizeViewer($request);
        abort_unless(in_array($section, MobileFeaturedCar::SECTIONS, true), 404);

        $validated = $request->validate([
            'car_ids' => ['present', 'array', 'max:50'],
            'car_ids.*' => ['integer', 'distinct', 'exists:cars,id'],
        ]);

        DB::transaction(function () use ($section, $validated): void {
            MobileFeaturedCar::query()->where('section', $section)->delete();

            foreach (array_values($validated['car_ids']) as $index => $carId) {
                MobileFeaturedCar::query()->create(['section' => $section, 'car_id' => $carId, 'sort_order' => $index + 1]);
            }
        });
        HomeBuilder::flush();

        return $this->featured($request);
    }

    /**
     * Car picker for the featured sections.
     */
    public function searchCars(Request $request): ApiResponse
    {
        $this->authorizeViewer($request);

        $search = trim((string) $request->query('search', ''));

        $cars = Car::query()->with('brand:id,name')
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('name->ar', 'like', "%{$search}%")->orWhere('name->en', 'like', "%{$search}%")->orWhere('model', 'like', "%{$search}%")))
            ->orderByDesc('is_active')->latest('id')
            ->limit(20)
            ->get();

        return $this->respondSuccess($cars->map(fn (Car $car) => $this->presentCar($car))->values());
    }

    /* ------------------------------------------------------------------ Helpers */

    /**
     * @return array<string, mixed>
     */
    private function validateBanner(Request $request, bool $creating): array
    {
        $image = ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'];

        $validated = $request->validate([
            'type' => [$creating ? 'required' : 'sometimes', Rule::in(MobileBanner::TYPES)],
            'placement' => [$creating ? 'required' : 'sometimes', Rule::in(MobileBanner::PLACEMENTS)],
            'title' => ['sometimes', 'nullable', 'array'],
            'title.ar' => ['nullable', 'string', 'max:150'],
            'title.en' => ['nullable', 'string', 'max:150'],
            'subtitle' => ['sometimes', 'nullable', 'array'],
            'subtitle.ar' => ['nullable', 'string', 'max:255'],
            'subtitle.en' => ['nullable', 'string', 'max:255'],
            'image' => [$creating ? 'required' : 'sometimes', ...$image],
            'image_en' => ['sometimes', 'nullable', ...$image],
            'action_type' => ['sometimes', Rule::in(MobileBanner::ACTIONS)],
            'action_value' => ['nullable', 'string', 'max:500', Rule::requiredIf(fn () => ! in_array($request->input('action_type', 'none'), ['none'], true))],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        if (($validated['action_type'] ?? null) === 'url' && ! filter_var($validated['action_value'] ?? '', FILTER_VALIDATE_URL)) {
            throw ValidationException::withMessages(['action_value' => 'A valid URL is required.']);
        }

        unset($validated['image'], $validated['image_en']);

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentBanner(MobileBanner $banner): array
    {
        return [
            'id' => $banner->id,
            'type' => $banner->type,
            'placement' => $banner->placement,
            'title' => $banner->title ?? ['ar' => null, 'en' => null],
            'subtitle' => $banner->subtitle ?? ['ar' => null, 'en' => null],
            'image' => $banner->image,
            'image_en' => $banner->image_en,
            'action_type' => $banner->action_type,
            'action_value' => $banner->action_value,
            'sort_order' => $banner->sort_order,
            'is_active' => $banner->is_active,
            'is_live' => $banner->is_active && (! $banner->starts_at || $banner->starts_at->isPast()) && (! $banner->ends_at || $banner->ends_at->isFuture()),
            'starts_at' => $banner->starts_at?->toIso8601String(),
            'ends_at' => $banner->ends_at?->toIso8601String(),
            'views_count' => $banner->views_count,
            'clicks_count' => $banner->clicks_count,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentCar(Car $car): array
    {
        return [
            'id' => $car->id,
            'name' => (string) $car->name,
            'brand' => $car->brand ? (string) $car->brand->name : null,
            'year' => $car->year,
            'image' => $car->main_image,
            'price' => $car->current_price ?? $car->cash_price,
            'is_active' => (bool) $car->is_active,
        ];
    }

    /**
     * @param  list<string>  $paths
     */
    private function deleteImages(array $paths): void
    {
        foreach ($paths as $path) {
            if ($path !== '' && ! str_starts_with($path, 'http')) {
                rescue(fn () => Storage::disk('public')->delete($path), null, false);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsPayload(Request $request, MobileSettings $settings): array
    {
        $base = rtrim($request->getSchemeAndHttpHost().$request->getBasePath(), '/');

        return [
            'settings' => $settings->all(),
            'otp_channels' => MobileSettings::OTP_CHANNELS,
            'home_blocks' => MobileSettings::HOME_BLOCKS,
            'sections' => MobileFeaturedCar::SECTIONS,
            'integration' => [
                'mobile_api' => "{$base}/api/v1/mobile",
                'store_api' => "{$base}/api/v1/store",
            ],
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function range(Request $request): array
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $to = isset($validated['to']) ? Carbon::parse($validated['to'])->endOfDay() : now()->endOfDay();
        $from = isset($validated['from']) ? Carbon::parse($validated['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        return [$from, $to];
    }

    private function authorizeAdmin(Request $request): Employee
    {
        /** @var Employee|null $employee */
        $employee = $request->user('employee');

        abort_unless($employee && $employee->isAdmin(), 403, 'Unauthorized. Admin access required.');

        return $employee;
    }

    private function authorizeViewer(Request $request): void
    {
        /** @var Employee|null $employee */
        $employee = $request->user('employee');

        $allowed = $employee && ($employee->isAdmin() || rescue(
            fn () => $employee->hasPermissionTo('manage-module-mobile-app', 'employee'),
            false,
            false,
        ));

        abort_unless($allowed, 403, 'Unauthorized.');
    }
}
