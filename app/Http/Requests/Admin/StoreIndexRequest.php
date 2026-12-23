<?php

namespace App\Http\Requests\Admin;

use App\Domain\Stores\Enums\AdminStoreSort;
use App\Domain\Stores\Enums\StoreStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The query of the admin store list (contracts/admin.md §Store list). An empty parameter arrives as
 * null, so it counts as not sent.
 */
class StoreIndexRequest extends FormRequest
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
            'status' => ['nullable', Rule::enum(StoreStatus::class)],
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::enum(AdminStoreSort::class)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function status(): ?StoreStatus
    {
        return $this->enum('status', StoreStatus::class);
    }

    public function search(): ?string
    {
        return $this->validated('q');
    }

    public function sort(): ?AdminStoreSort
    {
        return $this->enum('sort', AdminStoreSort::class);
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE);
    }
}
