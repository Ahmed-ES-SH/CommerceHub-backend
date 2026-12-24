<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Stores\Models\Store;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * `POST /api/vendor/orders/{number}/fulfillment` (US-ORD-01 AC2). The rules of the steps are tested
 * on AdvanceFulfillment.
 */

/**
 * @param  array<string, mixed>  $body
 */
function sendDeliveryStep(Order $order, array $body): TestResponse
{
    Sanctum::actingAs($order->store->owner);

    return test()->postJson("/api/vendor/orders/{$order->number}/fulfillment", $body);
}

/**
 * The order's statuses, times and history, to show that a request changed nothing.
 *
 * @return array{array<string, mixed>, int}
 */
function deliveryFootprint(Order $order): array
{
    return [$order->fresh()->getAttributes(), OrderStatusChange::query()->where('order_id', $order->id)->count()];
}

it('moves the delivery through every step as the seller and answers the order as it is then', function () {
    $order = paidOrder();

    foreach (['processing', 'shipped', 'delivered'] as $step) {
        $response = sendDeliveryStep($order, ['to' => $step])->assertOk()->assertJsonPath('data.fulfillment_status', $step);
    }

    $steps = OrderStatusChange::query()->where('order_id', $order->id)->where('actor_type', OrderActorType::Vendor)->orderBy('id')->get();
    expect($steps->pluck('to_value')->all())->toBe(['processing', 'shipped', 'delivered'])
        ->and($steps->pluck('actor_id')->unique()->all())->toBe([$order->store->owner_id]);
    $response->assertExactJson($this->getJson("/api/vendor/orders/{$order->number}")->json());
});

it('changes nothing when the step the order is at is sent again', function () {
    $order = advanceDelivery(paidOrder(), FulfillmentStatus::Processing);
    $before = deliveryFootprint($order);
    $this->travel(1)->hours();

    sendDeliveryStep($order, ['to' => 'processing'])->assertOk()->assertJsonPath('data.fulfillment_status', 'processing');

    expect(deliveryFootprint($order))->toBe($before);
});

it('returns 409 ILLEGAL_TRANSITION for a skipped step and changes nothing', function () {
    $order = paidOrder();
    $before = deliveryFootprint($order);

    sendDeliveryStep($order, ['to' => 'shipped'])
        ->assertConflict()
        ->assertJsonPath('code', 'ILLEGAL_TRANSITION');

    expect(deliveryFootprint($order))->toBe($before);
});

it('returns 422 on `to` when it names no delivery step', function (array $body) {
    $order = paidOrder();
    $before = deliveryFootprint($order);

    sendDeliveryStep($order, $body)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors('to');

    expect(deliveryFootprint($order))->toBe($before);
})->with([
    'missing' => [[]],
    'where a delivery starts' => [['to' => 'unfulfilled']],
    'an unknown word' => [['to' => 'packed']],
]);

it('returns 404 for another store\'s order and leaves it as it is', function () {
    $order = paidOrder();
    $before = deliveryFootprint($order);
    Sanctum::actingAs(Store::factory()->sellable()->create()->owner);

    $this->postJson("/api/vendor/orders/{$order->number}/fulfillment", ['to' => 'processing'])
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');

    expect(deliveryFootprint($order))->toBe($before);
});

it('lets the demo seller move an order while the customer stays hidden', function () {
    $order = paidOrder();
    $order->user->update(['name' => 'Omar Khaled']);
    $order->store->owner->forceFill(['is_demo' => true, 'demo_role' => DemoRole::Vendor])->save();

    sendDeliveryStep($order, ['to' => 'processing'])
        ->assertOk()
        ->assertJsonPath('data.fulfillment_status', 'processing')
        ->assertJsonPath('data.customer_name', 'O••• K•••');
});
