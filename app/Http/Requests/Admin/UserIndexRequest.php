<?php

namespace App\Http\Requests\Admin;

use App\Domain\Identity\Enums\AdminUserRole;
use App\Domain\Identity\Enums\AdminUserSort;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The query of the admin user list (contracts/admin.md §User list). An empty parameter arrives as
 * null, so it counts as not sent.
 */
class UserIndexRequest extends FormRequest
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
            'q' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::enum(AdminUserRole::class)],
            'sort' => ['nullable', Rule::enum(AdminUserSort::class)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function search(): ?string
    {
        return $this->validated('q');
    }

    public function role(): ?AdminUserRole
    {
        return $this->enum('role', AdminUserRole::class);
    }

    public function sort(): ?AdminUserSort
    {
        return $this->enum('sort', AdminUserSort::class);
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE);
    }
}
