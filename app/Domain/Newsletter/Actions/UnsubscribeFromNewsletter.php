<?php

namespace App\Domain\Newsletter\Actions;

use App\Domain\Newsletter\Models\NewsletterSubscriber;

/**
 * Takes an address off a store's list. An unknown or already removed address and a deleted store
 * change nothing, and the date is set once.
 */
class UnsubscribeFromNewsletter
{
    public function handle(int $storeId, #[\SensitiveParameter] string $email): void
    {
        NewsletterSubscriber::query()
            ->where('store_id', $storeId)
            ->where('email', $email)
            ->active()
            ->update(['unsubscribed_at' => now()]);
    }
}
