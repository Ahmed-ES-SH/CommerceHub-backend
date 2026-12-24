<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderSort;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The query of the seller's order list (contracts/vendor.md §Order list). An empty parameter
 * arrives as null, so it counts as not sent.
 */
class OrderIndexRequest extends FormRequest
{
    private const int DEFAULT_PER_PAGE = 10;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::enum(OrderStatus::class)],
            'payment_status' => ['nullable', Rule::enum(PaymentStatus::class)],
            'fulfillment_status' => ['nullable', Rule::enum(FulfillmentStatus::class)],
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::enum(OrderSort::class)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    /** @return array{status: ?OrderStatus, payment_status: ?PaymentStatus, fulfillment_status: ?FulfillmentStatus, q: ?string, sort: ?OrderSort} */
    public function filters(): array
    {
        return [
            'status' => $this->enum('status', OrderStatus::class),
            'payment_status' => $this->enum('payment_status', PaymentStatus::class),
            'fulfillment_status' => $this->enum('fulfillment_status', FulfillmentStatus::class),
            'q' => $this->validated('q'),
            'sort' => $this->enum('sort', OrderSort::class),
        ];
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE);
    }
}
