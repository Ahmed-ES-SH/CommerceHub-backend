<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Newsletter\Queries\ListVendorSubscribers;
use App\Domain\Newsletter\Support\SubscriberCsv;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\NewsletterSubscriberIndexRequest;
use App\Http\Resources\NewsletterSubscriberResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * The newsletter list of the signed-in seller's store (US-NEWS-03). Both endpoints only read, so a
 * suspended store uses them too.
 */
#[Group('Vendor', weight: 3)]
class NewsletterSubscriberController extends Controller
{
    public function index(NewsletterSubscriberIndexRequest $request, Store $store, ListVendorSubscribers $listVendorSubscribers): AnonymousResourceCollection
    {
        $subscribers = $listVendorSubscribers->subscribers($store, $request->search(), $request->user())
            ->paginate($request->perPage())
            ->withQueryString();

        return NewsletterSubscriberResource::collection($subscribers)
            ->additional(['meta' => $listVendorSubscribers->summary($store, $request->user())]);
    }

    /**
     * The file is built from one query before anything is sent, so its count and rows agree and a
     * failure is an error answer, never half a file.
     */
    public function export(Request $request, Store $store, ListVendorSubscribers $listVendorSubscribers): Response
    {
        $subscribers = $listVendorSubscribers->subscribers($store, null, $request->user())->get();
        $file = SubscriberCsv::write($store, $request->user(), $subscribers);

        return response($file, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Length' => (string) strlen($file),
            'X-Subscriber-Count' => (string) $subscribers->count(),
            'Cache-Control' => 'no-store',
        ]);
    }
}
