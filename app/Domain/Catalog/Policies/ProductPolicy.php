<?php

namespace App\Domain\Catalog\Policies;

use App\Domain\Catalog\Models\Product;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use Illuminate\Auth\Access\Response;

/**
 * Product tenant isolation, second line: store-scoped lookups already hide another tenant's
 * product (research R15). The owning Store is passed as a policy argument because resolving a
 * user's has-one store relation would query the database while lazy loading is disabled. Callers
 * authorize with `$user->can('update', [$product, $store])`. Ownership failures answer 404 (FR-041,
 * spec §20.1).
 */
class ProductPolicy
{
    public function view(User $user, Product $product, Store $store): Response
    {
        return $this->ownerOnly($user, $product, $store);
    }

    public function update(User $user, Product $product, Store $store): Response
    {
        return $this->ownerOnly($user, $product, $store);
    }

    public function delete(User $user, Product $product, Store $store): Response
    {
        return $this->ownerOnly($user, $product, $store);
    }

    private function ownerOnly(User $user, Product $product, Store $store): Response
    {
        return $this->isOwner($user, $product, $store)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * Compares ids directly so neither the user's store nor the product's store relation is loaded.
     */
    private function isOwner(User $user, Product $product, Store $store): bool
    {
        return (int) $store->owner_id === (int) $user->id
            && (int) $product->store_id === (int) $store->id;
    }
}
