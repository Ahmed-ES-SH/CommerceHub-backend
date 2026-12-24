<?php

namespace App\Domain\Alerts\Models;

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Database\Factories\AdminAlertFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something an admin must look at (data-model.md §AdminAlert). Raised only through
 * RaiseAdminAlert, at most one open alert per (type, order).
 */
#[UseFactory(AdminAlertFactory::class)]
#[Fillable([
    'type', 'order_id', 'store_id', 'payment_event_id', 'message', 'context', 'resolved_at',
    'resolved_by', 'resolution_note',
])]
class AdminAlert extends Model
{
    /** @use HasFactory<AdminAlertFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AdminAlertType::class,
            'context' => 'array',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * The admin who closed the alert.
     *
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
