<?php

declare(strict_types=1);

namespace App\Modules\Agency\Http\Resources;

use App\Models\Car;
use App\Modules\Agency\Models\Agency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A car together with the agencies holding it.
 *
 * @mixin Car
 */
class AgencyCarResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->getTranslation('name', app()->getLocale(), false) ?: $this->name,
            'model' => $this->model,
            'year' => $this->year,
            'thumbnail' => $this->thumbnail,
            'brand' => $this->brand
                ? ($this->brand->getTranslation('name', app()->getLocale(), false) ?: $this->brand->name)
                : null,
            'total_quantity' => (int) $this->agencies->sum('pivot.quantity'),
            'agencies' => $this->agencies->map(fn (Agency $agency): array => [
                'id' => $agency->id,
                'name' => $agency->name,
                'quantity' => (int) $agency->pivot->quantity,
            ])->values()->all(),
        ];
    }
}
