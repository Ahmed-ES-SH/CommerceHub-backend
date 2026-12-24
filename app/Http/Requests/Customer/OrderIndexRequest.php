<?php

namespace App\Http\Requests\Customer;

use App\Domain\Orders\Enums\OrderGroup;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The query of the shopper's order list (contracts/customer.md §Order list). An empty parameter
 * arrives as null, so it counts as not sent.
 */
class OrderIndexRequest extends FormRequest
{
    private const int DEFAULT_PER_PAGE = 20;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'group' => ['nullable', Rule::enum(OrderGroup::class)],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function group(): ?OrderGroup
    {
        return $this->enum('group', OrderGroup::class);
    }

    public function search(): ?string
    {
        return $this->validated('q');
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE);
    }
}
