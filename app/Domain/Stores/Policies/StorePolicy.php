<?php

namespace App\Domain\Stores\Policies;

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use Illuminate\Auth\Access\Response;

/**
 * Store tenant isolation, second line: store-scoped lookups already hide another tenant's store
 * (research R15). An ownership failure therefore answers 404, exactly like a missing record, so a
 * store's existence never leaks (FR-041, spec §20.1).
 */
class StorePolicy
{
    public function update(User $user, Store $store): Response
    {
        return $this->ownerOnly($user, $store);
    }

    public function resubmit(User $user, Store $store): Response
    {
        return $this->ownerOnly($user, $store);
    }

    public function delete(User $user, Store $store): Response
    {
        return $this->ownerOnly($user, $store);
    }

    public function updateLogo(User $user, Store $store): Response
    {
        return $this->ownerOnly($user, $store);
    }

    public function startStripeOnboarding(User $user, Store $store): Response
    {
        return $this->ownerOnly($user, $store);
    }

    /**
     * Covers approve, reject, suspend and reactivate. Owning the store grants nothing here.
     */
    public function review(User $user, Store $store): Response
    {
        return $user->isPlatformAdmin()
            ? Response::allow()
            : Response::deny();
    }

    private function ownerOnly(User $user, Store $store): Response
    {
        return $this->isOwner($user, $store)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * Compares ids directly: the `owner` relation must never be loaded (lazy loading is disabled).
     */
    private function isOwner(User $user, Store $store): bool
    {
        return (int) $store->owner_id === (int) $user->id;
    }
}
