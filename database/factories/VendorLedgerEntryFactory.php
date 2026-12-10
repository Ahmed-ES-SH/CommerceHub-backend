<?php

namespace Database\Factories;

use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Orders\Models\Order;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VendorLedgerEntry>
 */
#[UseModel(VendorLedgerEntry::class)]
class VendorLedgerEntryFactory extends Factory
{
    public function configure(): static
    {
        return $this->afterMaking(function (VendorLedgerEntry $entry): void {
            if ($entry->order_id !== null) {
                $entry->store_id = Order::query()->findOrFail($entry->order_id)->store_id;
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $order = Order::factory();

        return [
            'type' => LedgerEntryType::SaleCredit,
            'amount_cents' => 10000,
            'order_id' => $order,
            'payout_id' => null,
            'available_at' => now(),
        ];
    }

    public function saleCredit(Order $order): static
    {
        return $this->state(fn (array $attributes) => [
            'store_id' => $order->store_id,
            'type' => LedgerEntryType::SaleCredit,
            'amount_cents' => 10000,
            'order_id' => $order->id,
            'payout_id' => null,
        ]);
    }

    public function refundDebit(Order $order): static
    {
        return $this->state(fn (array $attributes) => [
            'store_id' => $order->store_id,
            'type' => LedgerEntryType::RefundDebit,
            'amount_cents' => -10000,
            'order_id' => $order->id,
            'payout_id' => null,
        ]);
    }

    public function payoutDebit(VendorPayout $payout): static
    {
        return $this->state(fn (array $attributes) => [
            'store_id' => $payout->store_id,
            'type' => LedgerEntryType::PayoutDebit,
            'amount_cents' => -$payout->amount_cents,
            'order_id' => null,
            'payout_id' => $payout->id,
        ]);
    }

    public function available(): static
    {
        return $this->state(fn (array $attributes) => ['available_at' => now()->subDay()]);
    }

    public function pending(): static
    {
        return $this->state(fn (array $attributes) => ['available_at' => now()->addDay()]);
    }
}
