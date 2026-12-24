<?php

namespace App\Http\Resources;

use App\Domain\Stores\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The store of a shopper's order: its look, and whether it can sell now. The shopper is never told
 * why it can't, so no status or reason is sent.
 *
 * @mixin Store
 */
class OrderStoreResource extends JsonResource
{
    /**
     * @return array{id: int, slug: string, name: string, theme: object, logo: array{urls: object}|null, is_available: bool}
     */
    public function toArray(Request $request): array
    {
        $card = StoreCardResource::make($this->resource)->resolve($request);

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'theme' => $card['theme'],
            'logo' => $card['logo'],
            'is_available' => $this->canSell(),
        ];
    }
}
