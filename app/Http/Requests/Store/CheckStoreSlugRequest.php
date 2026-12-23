<?php

namespace App\Http\Requests\Store;

use App\Http\Requests\Concerns\ValidatesStoreInput;
use Dedoc\Scramble\Attributes\IgnoreParam;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates the web address named by the route with the rules of opening a store.
 */
#[IgnoreParam('slug', 'query')] // The rules describe the path parameter, not a second one in the query.
class CheckStoreSlugRequest extends FormRequest
{
    use ValidatesStoreInput;

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['slug' => $this->slugRules()];
    }

    /** @return array{slug: string} */
    public function validationData(): array
    {
        return ['slug' => $this->normalizeSlug((string) $this->route('slug'))];
    }

    public function slug(): string
    {
        return $this->validated('slug');
    }
}
