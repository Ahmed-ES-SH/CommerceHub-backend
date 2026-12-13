<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderStatusResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;

/**
 * Polled by the page the shopper returns to after paying. It only reads: the verified webhook is
 * what confirms an order (US-CHK-03 AC1).
 */
#[Group('Customer', weight: 2)]
class OrderStatusController extends Controller
{
    public function __invoke(Request $request, string $number): OrderStatusResource
    {
        return new OrderStatusResource($request->user()->orders()->where('number', $number)->firstOrFail());
    }
}
