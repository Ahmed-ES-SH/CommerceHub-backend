<?php

namespace App\Domain\Payments\Data;

use App\Domain\Stores\Models\Store;
use App\Support\FrontendUrl;
use RuntimeException;

/**
 * Where Stripe sends the shopper after the payment page: the store's payment result page, in the
 * shopper's language. It only reads the order's status, because coming back proves no payment
 * (spec §12). Built before the order exists, so a missing FRONTEND_URL fails before stock is reserved.
 */
final readonly class CheckoutPages
{
    private function __construct(private string $resultPage) {}

    /**
     * @throws RuntimeException when FRONTEND_URL is not set
     */
    public static function of(Store $store, string $locale): self
    {
        return new self(FrontendUrl::to("/{$locale}/checkout/{$store->slug}/return"));
    }

    public function successUrl(string $orderNumber): string
    {
        return "{$this->resultPage}?order={$orderNumber}";
    }

    public function cancelUrl(string $orderNumber): string
    {
        return "{$this->successUrl($orderNumber)}&canceled=1";
    }
}
