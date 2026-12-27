<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Enums\LedgerSort;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The query of the vendor ledger listing (contracts/vendor.md §History). An empty parameter arrives
 * as null, so it counts as not sent.
 */
class LedgerIndexRequest extends FormRequest
{
    public const DEFAULT_PER_PAGE = 20;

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
            'type' => ['nullable', Rule::enum(LedgerEntryType::class)],
            'sort' => ['nullable', Rule::enum(LedgerSort::class)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** @return array{type: ?LedgerEntryType, sort: ?LedgerSort} */
    public function filters(): array
    {
        return [
            'type' => $this->enum('type', LedgerEntryType::class),
            'sort' => $this->enum('sort', LedgerSort::class),
        ];
    }

    /**
     * The page size of the listing (contracts/README.md §Success shape).
     */
    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE);
    }
}
