<?php

declare(strict_types=1);

namespace App\Modules\Agency\Http\Controllers;

use App\Http\Api\Contracts\ApiResponse;
use App\Http\Controllers\Api\ApiBaseController;
use App\Modules\Agency\Http\Requests\AgencyRequest;
use App\Modules\Agency\Http\Resources\AgencyResource;
use App\Modules\Agency\Models\Agency;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AgencyController extends ApiBaseController
{
    private const MAX_PER_PAGE = 100;

    public function index(Request $request): ApiResponse
    {
        Gate::authorize('viewAny', Agency::class);

        $query = Agency::query()->withCarTotals()->orderBy('name');

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where('name', 'like', "%{$search}%");
        }

        if ($request->boolean('all')) {
            return $this->respondSuccess(
                AgencyResource::collection($query->get())->resolve(),
                'Agencies retrieved successfully'
            );
        }

        $perPage = min(max((int) $request->integer('per_page', 20), 1), self::MAX_PER_PAGE);
        $agencies = $query->paginate($perPage)->withQueryString();
        $agencies->setCollection(collect(AgencyResource::collection($agencies->getCollection())->resolve()));

        return $this->respondPaginated($agencies, 'Agencies retrieved successfully');
    }

    public function store(AgencyRequest $request): ApiResponse
    {
        Gate::authorize('create', Agency::class);

        $agency = Agency::create($request->validated());

        return $this->respondCreated($this->agencyData($agency), 'Agency created successfully');
    }

    public function show(Agency $agency): ApiResponse
    {
        Gate::authorize('view', $agency);

        return $this->respondSuccess($this->agencyData($agency));
    }

    public function update(AgencyRequest $request, Agency $agency): ApiResponse
    {
        Gate::authorize('update', $agency);

        $agency->update($request->validated());

        return $this->respondSuccess($this->agencyData($agency), 'Agency updated successfully');
    }

    public function destroy(Agency $agency): ApiResponse
    {
        Gate::authorize('delete', $agency);

        $agency->delete();

        return $this->respondDeleted('Agency deleted successfully');
    }

    /**
     * @return array<string, mixed>
     */
    private function agencyData(Agency $agency): array
    {
        return (new AgencyResource(Agency::query()->withCarTotals()->findOrFail($agency->id)))->resolve();
    }
}
