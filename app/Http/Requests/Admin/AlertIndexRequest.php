<?php

namespace App\Http\Requests\Admin;

use App\Domain\Alerts\Enums\AdminAlertState;
use App\Domain\Alerts\Enums\AdminAlertType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The query of the admin alert list (contracts/admin.md §Alert list). An empty parameter arrives as
 * null, so it counts as not sent.
 */
class AlertIndexRequest extends FormRequest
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
            'state' => ['nullable', Rule::enum(AdminAlertState::class)],
            'type' => ['nullable', Rule::enum(AdminAlertType::class)],
            'store' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function state(): AdminAlertState
    {
        return $this->enum('state', AdminAlertState::class) ?? AdminAlertState::Open;
    }

    public function type(): ?AdminAlertType
    {
        return $this->enum('type', AdminAlertType::class);
    }

    /**
     * The store filter: a store's web address.
     */
    public function storeSlug(): ?string
    {
        return $this->validated('store');
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE);
    }
}
