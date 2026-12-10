<?php

namespace App\Http\Controllers\Api\Public;

use App\Domain\Catalog\Queries\VariantAvailability;
use App\Http\Controllers\Controller;
use App\Http\Requests\Public\VariantAvailabilityRequest;
use Illuminate\Http\JsonResponse;

class VariantAvailabilityController extends Controller
{
    public function __invoke(VariantAvailabilityRequest $request, VariantAvailability $variantAvailability): JsonResponse
    {
        return response()->json([
            'data' => $variantAvailability->handle($request->variantIds()),
        ]);
    }
}
