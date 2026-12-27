<?php

namespace App\Console\Commands\Concerns;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\Support\OptionsSignature;
use App\Domain\Inventory\Actions\CommitStock;
use App\Domain\Inventory\Actions\ReserveStock;
use App\Domain\Ledger\Actions\RecordSaleCredit;
use App\Domain\Orders\Actions\TransitionOrder;
use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The paid order that a concurrency proof acts on.
 */
trait MakesProofPaidOrders
{
    private const int StartingStock = 5;

    private const int OrderedQuantity = 2;

    /**
     * A paid order for two units of each of two variants of a new store, made the way a payment makes
     * it: 3 of each are left and the store is credited.
     */
    private function makePaidOrder(): Order
    {
        $store = Store::factory()->sellable()->create();
        $variants = ProductVariant::factory()
            ->count(2)
            ->for(Product::factory()->for($store)->active()->create())
            ->withStock(self::StartingStock)
            ->sequence(...array_map(
                fn (array $attributes): array => ['attributes' => $attributes, 'options_signature' => OptionsSignature::from($attributes)],
                [['Size' => 'S'], ['Size' => 'M']],
            ))
            ->create();
        $order = Order::factory()->for($store)->create(['stripe_payment_intent_id' => 'pi_proof_'.Str::random(16)]);

        foreach ($variants as $variant) {
            OrderItem::factory()->for($order)->create(['variant_id' => $variant->id, 'quantity' => self::OrderedQuantity]);
        }

        DB::transaction(function () use ($order): void {
            $this->laravel->make(ReserveStock::class)->handle($order);
            $this->laravel->make(CommitStock::class)->handle($order);
            $this->laravel->make(TransitionOrder::class)->handle($order, new OrderTransition(
                status: OrderStatus::Confirmed,
                paymentStatus: PaymentStatus::Paid,
                actorType: OrderActorType::Stripe,
            ));
            $this->laravel->make(RecordSaleCredit::class)->handle($order);
        });

        return $order;
    }
}
