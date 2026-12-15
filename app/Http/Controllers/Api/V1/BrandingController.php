<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Api\Contracts\ApiResponse;
use App\Http\Controllers\Api\ApiBaseController;
use App\Services\BrandingService;

class BrandingController extends ApiBaseController
{
    public function show(BrandingService $branding): ApiResponse
    {
        return $this->respondSuccess($branding->payload(), 'Branding retrieved successfully');
    }
}
