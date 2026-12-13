<?php

namespace App\Domain\Catalog\Queries;

use App\Domain\Stores\Exceptions\StoreUnavailable;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use App\Support\ErrorCode;

class FindPublicStore
{
    /**
     * @throws ApiException
     */
    public function handle(string $slug): Store
    {
        $store = Store::query()->where('slug', $slug)->first();

        if ($store === null) {
            throw new ApiException(ErrorCode::NotFound, 'The requested store was not found.');
        }

        if (! $store->canSell()) {
            throw new StoreUnavailable($store);
        }

        return $store;
    }
}
