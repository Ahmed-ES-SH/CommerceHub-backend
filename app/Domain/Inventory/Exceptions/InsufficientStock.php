<?php

namespace App\Domain\Inventory\Exceptions;

use App\Support\ApiException;
use App\Support\ErrorCode;

/**
 * One or more order lines asked for more than is available (`on_hand - reserved`). Rendered as
 * `422 INSUFFICIENT_STOCK` with `details.variant_ids`.
 */
class InsufficientStock extends ApiException
{
    /**
     * @param  list<int>  $variantIds
     */
    public function __construct(public readonly array $variantIds)
    {
        parent::__construct(
            ErrorCode::InsufficientStock,
            'Some items in your cart are no longer available in the requested quantity.',
            ['variant_ids' => $variantIds],
        );
    }
}
