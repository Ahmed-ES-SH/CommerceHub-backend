<?php

namespace App\Http\Controllers\Api\Public;

use App\Domain\Catalog\Queries\FindPublicStore;
use App\Domain\Newsletter\Actions\SubscribeToNewsletter;
use App\Domain\Newsletter\Actions\UnsubscribeFromNewsletter;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Newsletter\SubscribeRequest;
use App\Http\Requests\Newsletter\UnsubscribeLinkRequest;
use App\Http\Resources\StoreCardResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signing up to a store's newsletter and leaving it (US-NEWS-01, US-NEWS-02). No answer says whether
 * an address is or was on the list.
 */
#[Group('Public', weight: 1)]
class NewsletterController extends Controller
{
    public function subscribe(SubscribeRequest $request, string $slug, FindPublicStore $findPublicStore, SubscribeToNewsletter $subscribeToNewsletter): JsonResponse
    {
        $store = $findPublicStore->handle($slug);

        // A bot gets the same answer, so it can't tell that nothing was saved.
        if (! $request->isFromBot()) {
            // The route is open to guests: an ended or unknown token just gives no user.
            $subscribeToNewsletter->handle($store, $request->validated('email'), $request->user('sanctum'));
        }

        return response()->json(['data' => ['status' => 'accepted']], Response::HTTP_ACCEPTED);
    }

    public function showUnsubscribe(UnsubscribeLinkRequest $request): JsonResponse
    {
        $store = Store::query()->find($request->storeId());

        return response()->json(['data' => [
            'email' => $request->email(),
            'store' => $store === null ? null : [
                'name' => $store->name,
                // Nothing says why a store is closed.
                'card' => $store->canSell() ? StoreCardResource::make($store->loadPublicProductCount()) : null,
            ],
        ]]);
    }

    public function unsubscribe(UnsubscribeLinkRequest $request, UnsubscribeFromNewsletter $unsubscribeFromNewsletter): JsonResponse
    {
        $unsubscribeFromNewsletter->handle($request->storeId(), $request->email());

        return response()->json(['data' => ['status' => 'unsubscribed']]);
    }
}
