<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Data\CheckoutPages;
use App\Domain\Payments\Data\CheckoutSessionRequest;
use App\Domain\Payments\Data\ExpireSessionRequest;
use App\Domain\Payments\Data\RefundRequest;
use App\Domain\Payments\Exceptions\CheckoutSessionCompleted;
use App\Domain\Payments\Exceptions\InvalidWebhookEvent;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use App\Domain\Payments\StripeGateway;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\Date;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;

/*
 * StripeGateway is the only class that talks to Stripe (FR-028, FR-034, research R6). Stripe is
 * faked at its HTTP client, so these tests see exactly what would go over the wire.
 */

/**
 * Records every Stripe API request and answers with a canned status and JSON body.
 */
function fakeStripeHttpClient(int $status = 200, array $body = ['id' => 'obj_test']): object
{
    $client = new class implements ClientInterface
    {
        /** @var list<array{method: string, url: string, headers: array<string, string>, params: array<string, mixed>, maxRetries: ?int}> */
        public array $requests = [];

        public int $status = 200;

        public array $body = [];

        /** @var list<array{int, array<string, mixed>}> answers to the first requests, before the canned one */
        public array $responses = [];

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            $headerMap = [];
            foreach ($headers as $header) {
                [$name, $value] = explode(': ', $header, 2);
                $headerMap[$name] = $value;
            }

            $this->requests[] = ['method' => $method, 'url' => $absUrl, 'headers' => $headerMap, 'params' => $params, 'maxRetries' => $maxNetworkRetries];

            [$status, $body] = array_shift($this->responses) ?? [$this->status, $this->body];

            return [json_encode($body), $status, []];
        }
    };

    $client->status = $status;
    $client->body = $body;
    ApiRequestor::setHttpClient($client);

    return $client;
}

function sessionRequestFor(Order $order): CheckoutSessionRequest
{
    return CheckoutSessionRequest::forOrder($order, CheckoutPages::of($order->store, 'en'), 'pmc_test_123');
}

beforeEach(function () {
    config([
        'services.stripe.secret' => 'sk_test_fake',
        'services.stripe.webhook_secret' => 'whsec_platform',
    ]);
});

afterEach(function () {
    ApiRequestor::setHttpClient(null);
});

describe('FR-028 outbound Stripe writes', function () {
    it('creates a platform Checkout Session for the order total with its idempotency key', function () {
        Date::setTestNow('2026-12-09 12:00:00');
        $order = Order::factory()->for(Store::factory()->sellable()->state(['slug' => 'cedar']))->create();
        $stripe = fakeStripeHttpClient(body: ['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.test/cs_test_1']);

        $session = app(StripeGateway::class)->createCheckoutSession(sessionRequestFor($order));

        expect($session)->toBe(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.test/cs_test_1']);

        $request = $stripe->requests[0];
        expect($request['url'])->toEndWith('/v1/checkout/sessions')
            ->and($request['headers']['Idempotency-Key'])->toBe("checkout-order-{$order->id}")
            ->and($request['params'])->toMatchArray([
                'mode' => 'payment',
                'client_reference_id' => $order->number,
                'metadata' => ['order_id' => (string) $order->id],
                'payment_method_configuration' => 'pmc_test_123',
                'expires_at' => now()->addMinutes(31)->getTimestamp(),
                'success_url' => "https://shop.test/en/checkout/cedar/return?order={$order->number}",
                'cancel_url' => "https://shop.test/en/checkout/cedar/return?order={$order->number}&canceled=1",
                'payment_intent_data' => ['metadata' => ['order_id' => (string) $order->id]],
            ])
            ->and($request['params']['payment_intent_data'])->not->toHaveKey('application_fee_amount')
            ->and($request['params']['payment_intent_data'])->not->toHaveKey('transfer_data')
            ->and($request['params']['line_items'][0]['price_data']['unit_amount'])->toBe($order->grand_total_cents)
            ->and($request['params']['line_items'][0]['price_data']['currency'])->toBe('usd');
    });

    it('expires a Checkout Session with a new idempotency key for each attempt', function () {
        $order = Order::factory()->create(['stripe_checkout_session_id' => 'cs_test_9']);
        $stripe = fakeStripeHttpClient();

        app(StripeGateway::class)->expireCheckoutSession(ExpireSessionRequest::forOrder($order));
        app(StripeGateway::class)->expireCheckoutSession(ExpireSessionRequest::forOrder($order));

        [$firstKey, $secondKey] = array_map(fn (array $request): string => $request['headers']['Idempotency-Key'], $stripe->requests);
        expect($stripe->requests[0]['url'])->toEndWith('/v1/checkout/sessions/cs_test_9/expire')
            ->and($firstKey)->toStartWith("expire-session-{$order->id}-")
            ->and($secondKey)->toStartWith("expire-session-{$order->id}-")->not->toBe($firstKey);
    });

    it('accepts that a session is closed when Stripe refuses because it already expired', function () {
        $order = Order::factory()->create(['stripe_checkout_session_id' => 'cs_test_9']);
        $stripe = fakeStripeHttpClient();
        $stripe->responses = [
            [400, ['error' => ['type' => 'invalid_request_error', 'message' => 'This session is not open.']]],
            [200, ['id' => 'cs_test_9', 'object' => 'checkout.session', 'status' => 'expired']],
        ];

        app(StripeGateway::class)->expireCheckoutSession(ExpireSessionRequest::forOrder($order));

        expect($stripe->requests[1])->method->toBe('get')->url->toEndWith('/v1/checkout/sessions/cs_test_9');
    });

    it('reports ORDER_ALREADY_PAID when the session to expire is already complete', function () {
        $order = Order::factory()->create(['stripe_checkout_session_id' => 'cs_test_9']);
        fakeStripeHttpClient()->responses = [
            [400, ['error' => ['type' => 'invalid_request_error', 'message' => 'This session is not open.']]],
            [200, ['id' => 'cs_test_9', 'object' => 'checkout.session', 'status' => 'complete']],
        ];

        expect(fn () => app(StripeGateway::class)->expireCheckoutSession(ExpireSessionRequest::forOrder($order)))
            ->toThrow(fn (CheckoutSessionCompleted $exception) => expect($exception->details)->toBe(['order_number' => $order->number]));
    });

    it('refunds the full payment on the platform account', function () {
        $order = Order::factory()->paid()->create(['stripe_payment_intent_id' => 'pi_test_7']);
        $stripe = fakeStripeHttpClient(body: ['id' => 're_test_1']);

        $refundId = app(StripeGateway::class)->createRefund(RefundRequest::forOrder($order));

        expect($refundId)->toBe('re_test_1')
            ->and($stripe->requests[0]['headers']['Idempotency-Key'])->toBe("refund-order-{$order->id}")
            ->and($stripe->requests[0]['params'])->toMatchArray([
                'payment_intent' => 'pi_test_7',
                'metadata' => ['order_id' => (string) $order->id],
            ])
            // Without an amount Stripe gives back everything that was paid, also when that was not the total.
            ->not->toHaveKey('amount');
    });

    it('turns a Stripe API error into PAYMENT_PROVIDER_UNAVAILABLE', function () {
        $order = Order::factory()->create();
        fakeStripeHttpClient(500, ['error' => ['type' => 'api_error', 'message' => 'Stripe is down']]);

        app(StripeGateway::class)->createCheckoutSession(sessionRequestFor($order));
    })->throws(PaymentProviderUnavailable::class);
});

describe('the mark of an order that the demo reset may delete', function () {
    it('goes to Stripe on the session, its payment and the refund of such an order only', function (
        Closure $makeOrder,
        array $mark,
    ) {
        $order = $makeOrder();
        $stripe = fakeStripeHttpClient(body: ['id' => 'obj_test', 'url' => 'https://checkout.stripe.test']);

        app(StripeGateway::class)->createCheckoutSession(sessionRequestFor($order));
        app(StripeGateway::class)->createRefund(RefundRequest::forOrder($order));

        $metadata = ['order_id' => (string) $order->id, ...$mark];
        [$session, $refund] = $stripe->requests;
        expect($session['params']['metadata'])->toBe($metadata)
            ->and($session['params']['payment_intent_data'])->toBe(['metadata' => $metadata])
            ->and($refund['params']['metadata'])->toBe($metadata);
    })->with([
        'a real buyer in the demo store' => [
            fn () => Order::factory()->for(Store::factory()->sellable()->state(['is_demo' => true]))
                ->create(['stripe_payment_intent_id' => 'pi_test_1']),
            ['demo_reset' => '1'],
        ],
        'a demo login in another store' => [
            fn () => Order::factory()->for(User::factory()->demo(DemoRole::Customer))
                ->create(['stripe_payment_intent_id' => 'pi_test_1']),
            ['demo_reset' => '1'],
        ],
        'a real buyer in another store' => [
            fn () => Order::factory()->create(['stripe_payment_intent_id' => 'pi_test_1']),
            [],
        ],
        'a seeded person, who is no login, in another store' => [
            fn () => Order::factory()->for(User::factory()->demo())->create(['stripe_payment_intent_id' => 'pi_test_1']),
            [],
        ],
    ]);
});

describe('slow Stripe', function () {
    it('stops a call after 10 seconds, 5 of them to connect, and never retries it', function () {
        $stripe = fakeStripeHttpClient();

        app(StripeGateway::class)->expireCheckoutSession(new ExpireSessionRequest('key', 'cs_test_9', 'CH-000001'));

        // The real HTTP client, which the fake replaces for this request.
        expect(CurlClient::instance())->getTimeout()->toBe(10)->getConnectTimeout()->toBe(5)
            ->and($stripe->requests[0]['maxRetries'])->toBe(0);
    });
});

describe('FR-034 inbound webhook verification', function () {
    it('accepts an event signed with the platform webhook secret', function () {
        $secret = 'whsec_platform';
        $payload = json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => 'checkout.session.completed', 'livemode' => false, 'data' => ['object' => []]]);

        $event = app(StripeGateway::class)->constructEvent($payload, stripeSignature($payload, $secret));

        expect($event->id)->toBe('evt_1');
    });

    it('rejects a bad signature', function (string $signingSecret) {
        $payload = json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => 'x', 'data' => ['object' => []]]);

        app(StripeGateway::class)->constructEvent($payload, stripeSignature($payload, $signingSecret));
    })->with([
        'forged secret' => ['whsec_forged'],
    ])->throws(InvalidWebhookEvent::class);

    it('rejects every event while the platform webhook secret is not configured', function () {
        config(['services.stripe.webhook_secret' => null]);
        $payload = json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => 'x', 'data' => ['object' => []]]);

        app(StripeGateway::class)->constructEvent($payload, stripeSignature($payload, ''));
    })->throws(InvalidWebhookEvent::class);
});
