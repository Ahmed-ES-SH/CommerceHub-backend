<?php

namespace App\Http\Requests\Concerns;

use App\Domain\Stores\Support\StoreLimits;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The web address and look of a store (data-model.md §Store), shared by the requests that open,
 * change and check a store.
 */
trait ValidatesStoreInput
{
    /**
     * The web address in the form it is stored in, so the rules and the lookups see the same value.
     */
    protected function normalizeSlug(string $slug): string
    {
        return Str::lower(Str::trim($slug));
    }

    /** @return list<string> */
    protected function slugRules(): array
    {
        return ['required', 'string', 'max:'.StoreLimits::MAX_SLUG_LENGTH, 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'];
    }

    /**
     * The optional color and typeface, both or neither. Keys without a rule are left out of the
     * validated data.
     *
     * @return array<string, array<mixed>>
     */
    protected function themeRules(): array
    {
        return [
            'theme' => ['sometimes', 'required', 'array'],
            'theme.primary_color' => ['required_with:theme', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'theme.font' => ['required_with:theme', 'string', Rule::in(config('commerce.fonts'))],
        ];
    }
}
