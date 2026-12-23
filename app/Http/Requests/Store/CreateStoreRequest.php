<?php

namespace App\Http\Requests\Store;

use App\Domain\Stores\Exceptions\StoreAlreadyExists;
use App\Domain\Stores\Support\StoreLimits;
use App\Http\Requests\Concerns\ValidatesStoreInput;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class CreateStoreRequest extends FormRequest
{
    use ValidatesStoreInput;

    /**
     * Owning a store is checked before the address: after a lost answer the seller sends the same
     * form again, and "that address is taken" would point at their own store.
     *
     * @throws StoreAlreadyExists
     */
    public function authorize(): bool
    {
        if ($this->user()->store()->exists()) {
            throw new StoreAlreadyExists;
        }

        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.StoreLimits::MAX_NAME_LENGTH],
            'slug' => [...$this->slugRules(), 'unique:stores,slug'],
            'description' => ['required', 'string', 'max:'.StoreLimits::MAX_DESCRIPTION_LENGTH],
            ...$this->themeRules(),
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('slug'))) {
            $this->merge(['slug' => $this->normalizeSlug($this->input('slug'))]);
        }
    }
}
