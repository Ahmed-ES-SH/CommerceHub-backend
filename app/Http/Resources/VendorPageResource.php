<?php

namespace App\Http\Resources;

use App\Domain\StorePages\Data\PageGoods;
use App\Domain\StorePages\Models\StorePage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The seller's view of the landing page (contracts/vendor.md `VendorPage`), with `goods` when they
 * are given.
 *
 * @mixin StorePage
 */
class VendorPageResource extends JsonResource
{
    public function __construct(StorePage $page, private readonly ?PageGoods $goods = null)
    {
        parent::__construct($page);
    }

    /**
     * @return array{draft_sections: array<int, mixed>, published_sections: array<int, mixed>, schema_version: int, published_at: ?string, draft_version: int, draft_saved_at: ?string, is_published_by_seller: bool, goods?: array<string, mixed>}
     */
    public function toArray(Request $request): array
    {
        return [
            'draft_sections' => $this->draft_sections,
            'published_sections' => $this->published_sections,
            'schema_version' => $this->schema_version,
            'published_at' => $this->published_at?->toIso8601String(),
            'draft_version' => $this->draft_version,
            'draft_saved_at' => $this->draft_saved_at?->toIso8601String(),
            'is_published_by_seller' => $this->resource->isPublishedBySeller(),
            'goods' => $this->when($this->goods !== null, fn (): array => PageGoodsResource::make($this->goods)->resolve($request)),
        ];
    }
}
