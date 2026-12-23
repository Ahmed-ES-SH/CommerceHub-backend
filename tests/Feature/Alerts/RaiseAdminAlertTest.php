<?php

use App\Domain\Alerts\Actions\RaiseAdminAlert;
use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Orders\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * Alerts are raised after commit, deduplicated per (type, order) while open, and never carry
 * secrets (FR-038, data-model.md §AdminAlert).
 */

describe('FR-038 RaiseAdminAlert', function () {
    it('keeps one open alert per type and order', function () {
        $order = Order::factory()->create();
        $raiseAdminAlert = app(RaiseAdminAlert::class);

        $raiseAdminAlert->handle(AdminAlertType::RefundFailed, 'Refund failed.', order: $order);
        $raiseAdminAlert->handle(AdminAlertType::RefundFailed, 'Refund failed again.', order: $order);
        $raiseAdminAlert->handle(AdminAlertType::AutoRefundAmountMismatch, 'Amount mismatch.', order: $order);

        expect(AdminAlert::query()->where('order_id', $order->id)->pluck('message')->sort()->values()->all())
            ->toBe(['Amount mismatch.', 'Refund failed.']);
    });

    it('opens a new alert once the previous one is resolved', function () {
        $order = Order::factory()->create();
        $raiseAdminAlert = app(RaiseAdminAlert::class);

        $raiseAdminAlert->handle(AdminAlertType::RefundFailed, 'Refund failed.', order: $order);
        AdminAlert::query()->update(['resolved_at' => now()]);
        $raiseAdminAlert->handle(AdminAlertType::RefundFailed, 'Refund failed again.', order: $order);

        expect(AdminAlert::query()->whereNull('resolved_at')->value('message'))->toBe('Refund failed again.');
    });

    it('writes one error line for a new alert, with ids and without the message, and none for a repeat', function () {
        Log::spy();
        $order = Order::factory()->create();
        $raiseAdminAlert = app(RaiseAdminAlert::class);

        $raiseAdminAlert->handle(AdminAlertType::RefundFailed, 'Refund to Mona Adel failed.', order: $order);
        $raiseAdminAlert->handle(AdminAlertType::RefundFailed, 'Refund to Mona Adel failed.', order: $order);

        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $message, array $context): bool => $context['type'] === 'refund_failed'
                && $context['order_id'] === $order->id
                && ! str_contains($message.json_encode($context), 'Mona'),
        );
    });

    it('records the order store and the alert context', function () {
        $order = Order::factory()->create();

        app(RaiseAdminAlert::class)->handle(AdminAlertType::RefundFailed, 'Refund failed.', order: $order, context: ['attempt' => 3]);

        $alert = AdminAlert::query()->sole();
        expect($alert->store_id)->toBe($order->store_id)
            ->and($alert->context)->toBe(['attempt' => 3]);
    });

    it('truncates the message to 500 characters and strips secrets, tokens and card numbers', function () {
        $message = 'Stripe said: key sk_test_51AbCdEfGhIjKlMn rejected for whsec_abc123XYZ, '
            .'Bearer 1|plainTextTokenValue card 4242 4242 4242 4242. '.str_repeat('x', 600);

        app(RaiseAdminAlert::class)->handle(AdminAlertType::WebhookProcessingFailed, $message);

        $stored = AdminAlert::query()->sole()->message;
        expect(mb_strlen($stored))->toBe(500)
            ->and($stored)->not->toContain('sk_test_51AbCdEfGhIjKlMn')
            ->not->toContain('whsec_abc123XYZ')
            ->not->toContain('plainTextTokenValue')
            ->not->toContain('4242 4242 4242 4242');
    });

    it('raises nothing until the surrounding transaction commits', function () {
        DB::transaction(function () {
            app(RaiseAdminAlert::class)->handle(AdminAlertType::WebhookProcessingFailed, 'Failed.');

            expect(AdminAlert::query()->count())->toBe(0);
        });

        expect(AdminAlert::query()->count())->toBe(1);
    });

    it('raises nothing when the surrounding transaction rolls back', function () {
        rescue(fn () => DB::transaction(function () {
            app(RaiseAdminAlert::class)->handle(AdminAlertType::WebhookProcessingFailed, 'Failed.');

            throw new RuntimeException('rolled back');
        }), report: false);

        expect(AdminAlert::query()->count())->toBe(0);
    });
});
