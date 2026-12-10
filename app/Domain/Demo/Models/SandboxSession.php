<?php

namespace App\Domain\Demo\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use Database\Factories\SandboxSessionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A temporary copy of a template store for one reviewer (P2: model only, no endpoints yet).
 */
#[UseFactory(SandboxSessionFactory::class)]
#[Fillable(['user_id', 'store_id', 'template_store_id', 'expires_at'])]
class SandboxSession extends Model
{
    /** @use HasFactory<SandboxSessionFactory> */
    use HasFactory, HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function templateStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'template_store_id');
    }
}
