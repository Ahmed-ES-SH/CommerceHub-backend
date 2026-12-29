<?php

namespace App\Domain\Newsletter\Actions;

use App\Domain\Identity\Models\User;
use App\Domain\Newsletter\Models\NewsletterSubscriber;
use App\Domain\Stores\Models\Store;

/**
 * Puts an address on the store's list, or brings back one that left (data-model.md
 * §NewsletterSubscriber). Nothing changes for someone who is on the list.
 */
class SubscribeToNewsletter
{
    public function handle(Store $store, #[\SensitiveParameter] string $email, ?User $user): void
    {
        // Two single statements: of two sign-ups at once neither fails on the unique rule, and
        // neither moves the date of someone who is on the list.
        NewsletterSubscriber::query()->fillAndInsertOrIgnore([[
            'store_id' => $store->id,
            'email' => $email,
            'user_id' => $user?->id,
            'subscribed_at' => now(),
        ]]);

        $store->newsletterSubscribers()
            ->where('email', $email)
            ->whereNotNull('unsubscribed_at')
            ->update(['user_id' => $user?->id, 'subscribed_at' => now(), 'unsubscribed_at' => null]);
    }
}
