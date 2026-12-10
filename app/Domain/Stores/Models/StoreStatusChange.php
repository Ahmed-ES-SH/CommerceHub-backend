<?php

namespace App\Domain\Stores\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use Database\Factories\StoreStatusChangeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of `store_status_history`, written with the status change it records.
 */
#[Table('store_status_history')]
#[UseFactory(StoreStatusChangeFactory::class)]
#[Fillable(['store_id', 'from_status', 'to_status', 'actor_type', 'actor_id', 'reason'])]
class StoreStatusChange extends Model
{
    /** @use HasFactory<StoreStatusChangeFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_status' => StoreStatus::class,
            'to_status' => StoreStatus::class,
            'actor_type' => StoreActorType::class,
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
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
