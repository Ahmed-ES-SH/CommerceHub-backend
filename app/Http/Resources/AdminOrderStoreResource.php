<?php

namespace App\Http\Resources;

use App\Domain\Stores\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The store of an order as the admin sees it (contracts/admin.md `AdminOrderStore`).
 *
 * @mixin Store
 */
class AdminOrderStoreResource extends JsonResource
{
    /**
     * @return array{id: int, slug: string, name: string, theme: object, logo: array{urls: object}|null, initials: string}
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
            'initials' => $card['initials'],
        ];
    }
}
