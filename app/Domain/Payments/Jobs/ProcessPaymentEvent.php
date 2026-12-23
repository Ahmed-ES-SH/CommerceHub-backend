<?php

namespace App\Domain\Payments\Jobs;

use App\Domain\Alerts\Actions\RaiseAdminAlert;
use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Payments\Exceptions\PaymentEventNotApplicable;
use App\Domain\Payments\Handlers\PaymentEventHandler;
use App\Domain\Payments\Models\PaymentEvent;
use App\Support\SecretRedactor;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Applies a stored Stripe event through the handler registered for its type (research R7/R8).
 * A state mismatch is recorded as `ignored` and never retried; any other error is retried, and
 * once the tries run out the event is `failed` (NFR-OPS-1) and payments:reconcile sends it again. The first
 * failure, and a payment that was ignored although no repeat explains it, raise a
 * `webhook_processing_failed` alert.
 */
#[Tries(5)]
#[Backoff(10, 30, 60, 120)]
class ProcessPaymentEvent implements ShouldQueue
{
    use Queueable;

    /**
     * SQLSTATE for a CHECK violation, which the order status guard trigger raises.
     */
    private const string CheckViolation = '23514';

    /**
     * The trigger function behind `orders_status_transition_guard`. PDO does not expose the
     * constraint name, but the error's CONTEXT line names the function that raised it.
     */
    private const string TransitionGuardFunction = 'orders_guard_status_transition()';

    public function __construct(public PaymentEvent $paymentEvent) {}

    public function handle(): void
    {
        if ($this->paymentEvent->isFinished()) {
            return;
        }

        $handler = $this->handlerFor($this->paymentEvent->type);

        if ($handler === null) {
            $this->whileUnfinished(fn () => $this->recordOutcome(PaymentEventOutcome::Ignored));

            return;
        }

        $this->paymentEvent->increment('attempts');
        $this->runHandler($handler);
    }

    /**
     * Runs the handler; a state mismatch is ignored, anything else is rethrown so the queue retries it.
     */
    private function runHandler(PaymentEventHandler $handler): void
    {
        try {
            $this->whileUnfinished(function () use ($handler): void {
                $handler->handle($this->paymentEvent);
                $this->recordOutcome(PaymentEventOutcome::Processed);
            });
        } catch (PaymentEventNotApplicable $exception) {
            $this->ignore($exception);
        } catch (QueryException $exception) {
            if (! $this->isRejectedTransition($exception)) {
                throw $exception;
            }

            $this->ignore($exception);
        }
    }

    /**
     * Called by the queue once every try has failed.
     */
    public function failed(?Throwable $exception): void
    {
        $error = SecretRedactor::redact($exception?->getMessage() ?? 'Unknown error.');

        $this->whileUnfinished(function () use ($error): void {
            $isFirstFailure = $this->paymentEvent->outcome === null;
            $this->paymentEvent->forceFill(['outcome' => PaymentEventOutcome::Failed, 'error' => $error])->save();

            // An event without an order has no unique open alert, so each later failure would add one more.
            if ($isFirstFailure) {
                $this->raiseAlert("failed: {$error}");
            }
        });
    }

    /**
     * Runs the change in a transaction, unless another try has already finished the event. The event is
     * locked and loaded again first, so jobs for the same event never handle it twice or overwrite its outcome.
     *
     * @param  Closure(): void  $change
     */
    private function whileUnfinished(Closure $change): void
    {
        DB::transaction(function () use ($change): void {
            $this->paymentEvent = PaymentEvent::query()->lockForUpdate()->findOrFail($this->paymentEvent->id);

            if (! $this->paymentEvent->isFinished()) {
                $change();
            }
        });
    }

    private function handlerFor(string $type): ?PaymentEventHandler
    {
        $handlerClass = config('commerce.webhook_handlers')[$type] ?? null;

        return $handlerClass === null ? null : app($handlerClass);
    }

    /**
     * Runs after the handler's rollback, which would also have dropped an alert raised inside it. The alert is
     * committed before the outcome, so a crash in between repeats it instead of losing it.
     */
    private function ignore(Throwable $exception): void
    {
        $error = SecretRedactor::redact($exception->getMessage());

        $this->whileUnfinished(fn () => $this->reportIgnored($exception, $error));
        $this->whileUnfinished(fn () => $this->recordOutcome(PaymentEventOutcome::Ignored, $error));
    }

    private function reportIgnored(Throwable $exception, string $error): void
    {
        $isExpected = $exception instanceof PaymentEventNotApplicable && $exception->isExpected;
        $writeLog = $isExpected ? Log::info(...) : Log::error(...);

        $writeLog('Ignored a Stripe event that no longer fits the order state.', [
            'payment_event_id' => $this->paymentEvent->id,
            'type' => $this->paymentEvent->type,
            'error' => $error,
        ]);

        if (! $isExpected && $this->paymentEvent->reportsPayment()) {
            $this->raiseAlert("reports a payment that was not applied to an order: {$error}");
        }
    }

    private function raiseAlert(string $problem): void
    {
        app(RaiseAdminAlert::class)->handle(
            AdminAlertType::WebhookProcessingFailed,
            "Stripe event {$this->paymentEvent->stripe_event_id} ({$this->paymentEvent->type}) {$problem}",
            order: $this->paymentEvent->order,
            paymentEvent: $this->paymentEvent,
        );
    }

    private function recordOutcome(PaymentEventOutcome $outcome, ?string $error = null): void
    {
        $this->paymentEvent->forceFill([
            'outcome' => $outcome,
            'processed_at' => now(),
            'error' => $error,
        ])->save();
    }

    private function isRejectedTransition(QueryException $exception): bool
    {
        return $exception->getCode() === self::CheckViolation
            && str_contains($exception->getMessage(), self::TransitionGuardFunction);
    }
}
