<?php

namespace App\Domain\Stores\Actions;

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Opens a user's one store (US-STORE-01): inserts it with the column-default `pending` status and
 * lets ChangeStoreStatus write the null → pending history row in the same transaction
 * (constitution IV). `submitted_at` uses the app clock, like the history row.
 */
class CreateStore
{
    public function __construct(private readonly ChangeStoreStatus $changeStoreStatus) {}

    /**
     * @throws ApiException STORE_ALREADY_EXISTS, also when a concurrent request wins the owner_id unique
     */
    public function handle(User $owner, string $name, string $slug, ?string $description): Store
    {
        try {
            $store = DB::transaction(function () use ($owner, $name, $slug, $description): Store {
                if ($owner->store()->exists()) {
                    throw new ApiException(ErrorCode::StoreAlreadyExists, 'This user already owns a store.');
                }

                $store = Store::query()->create([
                    'owner_id' => $owner->id,
                    'name' => $name,
                    'slug' => $slug,
                    'description' => $description,
                    'submitted_at' => now(),
                ]);

                $this->changeStoreStatus->recordCreation($store, StoreActorType::Vendor, $owner);

                return $store->refresh();
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! str_contains($exception->getMessage(), 'stores_owner_id_key')) {
                throw $exception;
            }

            throw new ApiException(ErrorCode::StoreAlreadyExists, 'This user already owns a store.', previous: $exception);
        }

        return $store;
    }
}
