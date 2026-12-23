<?php

namespace App\Domain\Alerts\Actions;

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Models\PaymentEvent;
use App\Support\SecretRedactor;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The only way to raise an admin alert (FR-038). It runs after the surrounding transaction
 * commits, so a rolled-back change never alerts, and `admin_alerts_open_unique` turns a repeat of
 * an open (type, order) alert into a no-op. A new alert also writes one error line to the log.
 */
class RaiseAdminAlert
{
    private const MESSAGE_MAX_LENGTH = 500;

    /**
     * @param  array<string, mixed>|null  $context
     */
    public function handle(
        AdminAlertType $type,
        string $message,
        ?Order $order = null,
        ?PaymentEvent $paymentEvent = null,
        ?array $context = null,
    ): void {
        $row = [
            'type' => $type->value,
            'order_id' => $order?->id,
            'store_id' => $order?->store_id,
            'payment_event_id' => $paymentEvent?->id,
            'message' => mb_substr(SecretRedactor::redact($message), 0, self::MESSAGE_MAX_LENGTH),
            'context' => $context === null ? null : json_encode($context, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::afterCommit(fn () => $this->store($row));
    }

    /**
     * Logs the type and ids only: a message can quote an error that contains personal data.
     *
     * @param  array<string, mixed>  $row
     */
    private function store(array $row): void
    {
        $isNew = AdminAlert::query()->insertOrIgnore($row) > 0;

        if ($isNew) {
            Log::error('Raised an admin alert.', Arr::only($row, ['type', 'order_id', 'store_id', 'payment_event_id']));
        }
    }
}
