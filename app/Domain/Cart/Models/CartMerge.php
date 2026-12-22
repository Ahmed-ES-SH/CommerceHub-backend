<?php

namespace App\Domain\Cart\Models;

use App\Domain\Identity\Models\User;
use Database\Factories\CartMergeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A guest cart merge that was already done (data-model.md §CartMerge). It is stored next to the
 * cart lines, not in the cache, so both are saved or neither is.
 */
#[UseFactory(CartMergeFactory::class)]
#[Fillable(['user_id', 'merge_id'])]
class CartMerge extends Model
{
    /** @use HasFactory<CartMergeFactory> */
    use HasFactory, MassPrunable;

    public const UPDATED_AT = null;

    private const int KeptDays = 30;

    /**
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(self::KeptDays));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
