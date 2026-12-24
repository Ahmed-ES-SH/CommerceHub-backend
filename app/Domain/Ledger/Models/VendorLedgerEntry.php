<?php

namespace App\Domain\Ledger\Models;

use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Enums\LedgerSort;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Database\Factories\VendorLedgerEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An append-only credit or debit in a store's vendor ledger.
 */
#[UseFactory(VendorLedgerEntryFactory::class)]
#[Fillable(['store_id', 'type', 'amount_cents', 'order_id', 'payout_id', 'available_at'])]
class VendorLedgerEntry extends Model
{
    /** @use HasFactory<VendorLedgerEntryFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => LedgerEntryType::class,
            'amount_cents' => 'integer',
            'available_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<VendorPayout, $this>
     */
    public function payout(): BelongsTo
    {
        return $this->belongsTo(VendorPayout::class);
    }

    /**
     * In the order the history lists them: between equal amounts the newest first, so pages are
     * stable.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function sorted(Builder $query, ?LedgerSort $sort = null): void
    {
        if ($sort === LedgerSort::Oldest) {
            $query->oldest()->orderBy('id');

            return;
        }

        match ($sort) {
            LedgerSort::Highest => $query->orderByDesc('amount_cents'),
            LedgerSort::Lowest => $query->orderBy('amount_cents'),
            null => null,
        };

        $query->latest()->orderByDesc('id');
    }
}
