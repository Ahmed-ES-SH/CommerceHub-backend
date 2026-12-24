<?php

namespace App\Http\Requests\Admin;

use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderSort;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The query of the admin order list (contracts/admin.md §Order list). An empty parameter arrives as
 * null, so it counts as not sent.
 */
class OrderIndexRequest extends FormRequest
{
    private const int DEFAULT_PER_PAGE = 20;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'store' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(OrderStatus::class)],
            'payment_status' => ['nullable', Rule::enum(PaymentStatus::class)],
            'fulfillment_status' => ['nullable', Rule::enum(FulfillmentStatus::class)],
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::enum(OrderSort::class)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    /**
     * The filters that were sent: a store's web address as `store`, and statuses keyed by their column.
     *
     * @return array<string, string>
     */
    public function filters(): array
    {
        // `0` can be a web address, so only what was not sent is left out.
        return array_filter(
            $this->safe()->only(['store', 'status', 'payment_status', 'fulfillment_status']),
            fn (?string $value): bool => $value !== null,
        );
    }

    public function search(): ?string
    {
        return $this->validated('q');
    }

    public function sort(): ?OrderSort
    {
        return $this->enum('sort', OrderSort::class);
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE);
    }
}
