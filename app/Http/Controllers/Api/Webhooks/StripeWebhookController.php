<?php

namespace App\Http\Controllers\Api\Webhooks;

use App\Domain\Payments\Actions\RecordPaymentEvent;
use App\Domain\Payments\Exceptions\InvalidWebhookEvent;
use App\Domain\Payments\Jobs\ProcessPaymentEvent;
use App\Domain\Payments\StripeGateway;
use App\Http\Controllers\Controller;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Stripe webhook ingest for the platform endpoint (FR-028, research R7):
 * verify, reject live mode, store once, queue processing until it has an outcome, answer fast.
 */
#[Group('Webhooks', weight: 5)]
class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, StripeGateway $stripe, RecordPaymentEvent $recordPaymentEvent): JsonResponse
    {
        try {
            $event = $stripe->constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'));
        } catch (InvalidWebhookEvent $exception) {
            return $this->reject('Rejected a Stripe webhook with an invalid signature.', ['reason' => $exception->getMessage()]);
        }

        if ($event->livemode) {
            return $this->reject('Rejected a live-mode Stripe webhook event.', ['event_id' => $event->id]);
        }

        $paymentEvent = $recordPaymentEvent->handle($event);

        // A redelivery re-queues an event that has no outcome yet: its first dispatch may have
        // failed after the row was stored. ProcessPaymentEvent runs the handler at most once.
        if ($paymentEvent->outcome === null) {
            ProcessPaymentEvent::dispatch($paymentEvent);
        }

        return response()->json(['received' => true]);
    }

    /**
     * Answers 400 so Stripe shows the delivery as failed, and logs why.
     *
     * @param  array<string, mixed>  $context
     */
    private function reject(string $reason, array $context): JsonResponse
    {
        Log::warning($reason, $context);

        return response()->json(['received' => false], 400);
    }
}
