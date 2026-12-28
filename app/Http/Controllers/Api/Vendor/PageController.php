<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\StorePages\Actions\PublishPage;
use App\Domain\StorePages\Actions\SavePageDraft;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\StorePages\Queries\LoadPageGoods;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\PublishPageRequest;
use App\Http\Requests\Vendor\SavePageDraftRequest;
use App\Http\Resources\VendorPageResource;
use Dedoc\Scramble\Attributes\Group;

/** Handles the authenticated vendor's landing page. */
#[Group('Vendor', weight: 3)]
class PageController extends Controller
{
    public function show(Store $store, LoadPageGoods $loadPageGoods): VendorPageResource
    {
        // A store without a row reads as an empty page; reading creates none.
        $page = $store->page ?? new StorePage;

        return new VendorPageResource($page, $loadPageGoods->forSeller($store, $page));
    }

    public function updateDraft(SavePageDraftRequest $request, Store $store, SavePageDraft $savePageDraft): VendorPageResource
    {
        return new VendorPageResource($savePageDraft->handle($store, $request->sections(), $request->integer('draft_version_seen')));
    }

    public function publish(PublishPageRequest $request, Store $store, PublishPage $publishPage): VendorPageResource
    {
        return new VendorPageResource($publishPage->handle($store, $request->integer('draft_version_seen')));
    }
}
