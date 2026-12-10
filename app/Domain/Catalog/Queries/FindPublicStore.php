<?php

namespace App\Domain\Catalog\Queries;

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
            throw new ApiException(
                ErrorCode::StoreUnavailable,
                'This store is currently unavailable.',
                ['store' => ['slug' => $store->slug, 'name' => $store->name]],
            );
        }

        return $store;
    }
}
