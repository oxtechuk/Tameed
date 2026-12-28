<?php

declare(strict_types=1);

namespace App\Modules\Agency\Http\Controllers;

use App\Http\Api\Contracts\ApiResponse;
use App\Http\Controllers\Api\ApiBaseController;
use App\Models\Car;
use App\Modules\Agency\Http\Requests\AgencyCarRequest;
use App\Modules\Agency\Http\Resources\AgencyCarResource;
use App\Modules\Agency\Models\Agency;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AgencyCarController extends ApiBaseController
{
    private const RELATIONS = ['brand', 'agencies'];

    private const MAX_PER_PAGE = 100;

    /**
     * List cars with the agencies holding them and the quantity at each one.
     */
    public function index(Request $request): ApiResponse
    {
        Gate::authorize('viewAny', Agency::class);

        $query = Car::query()->with(self::RELATIONS);

        if ($request->filled('agency_id')) {
            $query->whereHas('agencies', fn ($q) => $q->whereKey($request->integer('agency_id')));
        }

        if ($request->has('assigned')) {
            $request->boolean('assigned') ? $query->has('agencies') : $query->doesntHave('agencies');
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('model', 'like', "%{$search}%");
            });
        }

        $perPage = min(max((int) $request->integer('per_page', 20), 1), self::MAX_PER_PAGE);
        $cars = $query->latest('id')->paginate($perPage)->withQueryString();
        $cars->setCollection(collect(AgencyCarResource::collection($cars->getCollection())->resolve()));

        return $this->respondPaginated($cars, 'Agency cars retrieved successfully');
    }

    /**
     * Link a car to an agency, or change its quantity when already linked.
     */
    public function update(AgencyCarRequest $request, Agency $agency, Car $car): ApiResponse
    {
        Gate::authorize('update', $agency);

        $agency->cars()->syncWithoutDetaching([
            $car->id => ['quantity' => $request->integer('quantity')],
        ]);

        return $this->respondSuccess(
            (new AgencyCarResource($car->load(self::RELATIONS)))->resolve(),
            'Car linked to agency successfully'
        );
    }

    public function destroy(Agency $agency, Car $car): ApiResponse
    {
        Gate::authorize('update', $agency);

        $agency->cars()->detach($car->id);

        return $this->respondDeleted('Car unlinked from agency successfully');
    }
}
