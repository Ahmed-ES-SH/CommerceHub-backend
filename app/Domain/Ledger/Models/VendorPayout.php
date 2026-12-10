<?php

namespace App\Domain\Ledger\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use Database\Factories\VendorPayoutFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A platform-recorded payout to a store owner.
 */
#[UseFactory(VendorPayoutFactory::class)]
#[Fillable(['store_id', 'amount_cents', 'reference', 'note', 'paid_by', 'paid_at'])]
class VendorPayout extends Model
{
    /** @use HasFactory<VendorPayoutFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'paid_at' => 'datetime',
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
     * @return BelongsTo<User, $this>
     */
    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    /**
     * @return HasOne<VendorLedgerEntry, $this>
     */
    public function ledgerEntry(): HasOne
    {
        return $this->hasOne(VendorLedgerEntry::class, 'payout_id');
    }
}
