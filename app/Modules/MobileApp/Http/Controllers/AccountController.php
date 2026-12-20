<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Http\Controllers;

use App\Http\Api\Contracts\ApiResponse;
use App\Http\Controllers\Api\ApiBaseController;
use App\Http\Requests\Api\Store\BookingRequest;
use App\Http\Resources\Store\CarMiniResource;
use App\Models\Booking;
use App\Models\Car;
use App\Models\Lead;
use App\Modules\MobileApp\Models\MobileCustomer;
use App\Modules\MobileApp\Services\DeviceRegistry;
use App\Modules\MobileApp\Services\EventCollector;
use App\Services\Api\Store\BookingApiService;
use App\Services\Api\Store\Data\BookingData;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The logged-in customer: profile, favorites, finance requests, account deletion.
 */
class AccountController extends ApiBaseController
{
    /**
     * @return array<string, mixed>
     */
    public static function present(MobileCustomer $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'email' => $customer->email,
            'locale' => $customer->locale,
            'created_at' => $customer->created_at?->toIso8601String(),
        ];
    }

    public function me(Request $request): ApiResponse
    {
        $customer = $this->customer($request);

        return $this->respondSuccess([
            ...self::present($customer),
            'favorites_count' => $customer->favoriteCars()->count(),
            'bookings_count' => Booking::query()->where('client_phone', $customer->crmPhone())->count(),
        ]);
    }

    public function update(Request $request): ApiResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'locale' => ['sometimes', 'string', 'in:ar,en'],
        ]);

        $customer = $this->customer($request);
        $customer->fill($validated)->save();

        return $this->respondSuccess(self::present($customer), __('mobile-app::messages.profile_saved'));
    }

    /**
     * Account deletion (required by the App Store and Google Play): removes the customer, their
     * favorites and tokens, and detaches their analytics. Finance requests stay in the CRM.
     */
    public function destroy(Request $request): ApiResponse
    {
        $customer = $this->customer($request);

        DB::transaction(function () use ($customer): void {
            $customer->tokens()->delete();
            $customer->delete();
        });

        return $this->respondSuccess(null, __('mobile-app::messages.account_deleted'));
    }

    public function favorites(Request $request): ApiResponse
    {
        $cars = $this->customer($request)->favoriteCars()
            ->where('cars.is_active', true)
            ->with(['brand', 'category'])
            ->orderByPivot('created_at', 'desc')
            ->get();

        return $this->respondSuccess(CarMiniResource::collection($cars)->resolve());
    }

    public function addFavorite(Request $request, Car $car, DeviceRegistry $devices, EventCollector $events): ApiResponse
    {
        abort_unless($car->is_active, 404);

        $customer = $this->customer($request);
        $added = ! $customer->favoriteCars()->whereKey($car->id)->exists();

        if ($added) {
            $customer->favoriteCars()->attach($car->id, ['created_at' => now()]);
            $events->record($devices->touch($request, $customer), $customer, 'favorite_add', (string) $car->name, [], $car->id);
        }

        return $this->respondSuccess(['car_id' => $car->id, 'favorite' => true]);
    }

    public function removeFavorite(Request $request, Car $car): ApiResponse
    {
        $this->customer($request)->favoriteCars()->detach($car->id);

        return $this->respondSuccess(['car_id' => $car->id, 'favorite' => false]);
    }

    /**
     * The customer's finance / car requests (matched by their verified phone).
     */
    public function bookings(Request $request): ApiResponse
    {
        $bookings = Booking::query()
            ->where('client_phone', $this->customer($request)->crmPhone())
            ->with(['car.brand', 'car.category'])
            ->latest()
            ->paginate(20);

        $bookings->setCollection($bookings->getCollection()->map(fn (Booking $booking) => [
            'id' => $booking->id,
            'status' => $booking->status,
            'status_label' => $booking->status_label,
            'status_group' => Booking::STATUSES[$booking->status]['group'] ?? null,
            'booking_type' => $booking->booking_type,
            'down_payment' => $booking->down_payment,
            'duration_years' => $booking->duration_years,
            'monthly_installment' => $booking->monthly_installment,
            'total_price' => $booking->total_price,
            'car' => $booking->car ? (new CarMiniResource($booking->car))->resolve() : null,
            'created_at' => $booking->created_at?->toIso8601String(),
        ]));

        return $this->respondPaginated($bookings);
    }

    /**
     * New finance / test-drive request from the app: same rules and CRM flow as the web store
     * (lead, auto-assignment, notifications), with the verified name and phone of the customer.
     */
    public function storeBooking(Request $request, BookingApiService $service, DeviceRegistry $devices, EventCollector $events): ApiResponse
    {
        $customer = $this->customer($request);

        $input = [
            ...Arr::except($request->all(), ['client_phone', 'source', 'utm_source', 'marketing_channel']),
            'client_name' => $request->input('client_name') ?: $customer->name,
            'client_phone' => $customer->phone,
            'client_email' => $request->input('client_email') ?: $customer->email,
            'utm_source' => 'mobile_app',
            'utm_medium' => 'app',
            'marketing_channel' => 'تطبيق الجوال',
        ];

        $rules = (new BookingRequest)->rules();
        $validated = Validator::make($input, $rules)->validate();

        $car = Car::query()->findOrFail($validated['car_id']);
        $booking = $service->create(BookingData::fromRequest($validated, (float) ($car->current_price ?? $car->cash_price ?? 0)));
        $booking->forceFill(['source' => 'mobile_app'])->saveQuietly();

        if (! $customer->name) {
            $customer->forceFill(['name' => $booking->client_name])->save();
        }
        // Booking::created creates (or finds) the CRM lead of this phone.
        if (! $customer->lead_id) {
            $customer->forceFill(['lead_id' => Lead::query()->where('client_phone', $customer->crmPhone())->value('id')])->save();
        }

        $events->record($devices->touch($request, $customer), $customer, 'booking_created', (string) $car->name, ['booking_id' => $booking->id], $car->id);

        return $this->respondCreated([
            'booking_id' => $booking->id,
            'status' => $booking->status,
            'monthly_installment' => $booking->monthly_installment,
            'total_price' => $booking->total_price,
            'down_payment' => $booking->down_payment,
            'duration_years' => $booking->duration_years,
        ], __('mobile-app::messages.booking_created'));
    }

    private function customer(Request $request): MobileCustomer
    {
        /** @var MobileCustomer */
        return $request->user();
    }
}
