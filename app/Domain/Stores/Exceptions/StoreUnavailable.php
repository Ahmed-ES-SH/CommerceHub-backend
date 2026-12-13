<?php

namespace App\Domain\Stores\Exceptions;

use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use App\Support\ErrorCode;

/**
 * The store exists but cannot sell. Rendered as `404 STORE_UNAVAILABLE` with the store's slug and
 * name, so the frontend can show its "store unavailable" page.
 */
class StoreUnavailable extends ApiException
{
    public function __construct(Store $store)
    {
        parent::__construct(
            ErrorCode::StoreUnavailable,
            'This store is currently unavailable.',
            ['store' => ['slug' => $store->slug, 'name' => $store->name]],
        );
    }
}
