<?php

use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/*
 * Storefront cache revalidation (FR-016, research R12): tag POSTs to the frontend, debounced per
 * store for 10 seconds.
 */

beforeEach(function () {
    config(['services.revalidate' => ['url' => 'https://frontend.test/api/revalidate', 'secret' => 'revalidate-test-secret']]);
    Http::preventStrayRequests();
});

describe('FR-016 RevalidateStorefront', function () {
    it("posts the store's tag with the bearer secret", function () {
        Http::fake(['frontend.test/*' => Http::response(['revalidated' => true])]);
        $store = Store::factory()->create();

        dispatch(RevalidateStorefront::forStore($store));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://frontend.test/api/revalidate'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer revalidate-test-secret')
            && $request->data() === ['tags' => ["store:{$store->id}"]]);
    });

    it('posts the featured and store-directory tags for the platform home', function () {
        Http::fake(['frontend.test/*' => Http::response()]);

        dispatch(RevalidateStorefront::forPlatformHome());

        Http::assertSent(fn (Request $request) => $request->data() === ['tags' => ['featured', 'store-directory']]);
    });

    it('drops a second dispatch for the same store while the first is queued', function () {
        Queue::fake();
        [$store, $otherStore] = Store::factory()->count(2)->create();

        dispatch(RevalidateStorefront::forStore($store));
        dispatch(RevalidateStorefront::forStore($store));
        dispatch(RevalidateStorefront::forStore($otherStore));
        dispatch(RevalidateStorefront::forPlatformHome());
        dispatch(RevalidateStorefront::forPlatformHome());

        Queue::assertPushed(RevalidateStorefront::class, 3);
    });

    it('lets the same store through again once its 10 second window has passed', function () {
        Queue::fake();
        $store = Store::factory()->create();

        dispatch(RevalidateStorefront::forStore($store));
        $this->travel(9)->seconds();
        dispatch(RevalidateStorefront::forStore($store));
        $this->travel(2)->seconds();
        dispatch(RevalidateStorefront::forStore($store));

        Queue::assertPushed(RevalidateStorefront::class, 2);
    });

    it('queues an edit saved while the job is calling the frontend', function () {
        config(['queue.default' => 'database']);
        $store = Store::factory()->create();
        Http::fake(['frontend.test/*' => function () use ($store) {
            dispatch(RevalidateStorefront::forStore($store));

            return Http::response();
        }]);
        dispatch(RevalidateStorefront::forStore($store));

        Artisan::call('queue:work', ['--once' => true]);

        Http::assertSentCount(1);
        expect(DB::table('jobs')->count())->toBe(1);
    });

    it('is queued after commit with 3 tries', function () {
        config(['queue.default' => 'database']);

        $job = RevalidateStorefront::forPlatformHome();
        dispatch($job);

        expect($job->afterCommit)->toBeTrue()
            ->and(json_decode(DB::table('jobs')->sole()->payload, true)['maxTries'])->toBe(3);
    });

    it('throws on a failed response so the queue retries, then logs once retries run out', function () {
        Http::fake(['frontend.test/*' => Http::response(status: 503)]);
        Log::spy();
        $job = RevalidateStorefront::forPlatformHome();

        expect(fn () => $job->handle())->toThrow(RequestException::class);
        $job->failed(new RuntimeException('Service Unavailable'));

        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => $context['tags'] === ['featured', 'store-directory']);
    });

    it('does nothing when no revalidation URL is configured', function () {
        config(['services.revalidate.url' => null]);
        Http::fake();

        dispatch(RevalidateStorefront::forPlatformHome());

        Http::assertNothingSent();
    });
});
