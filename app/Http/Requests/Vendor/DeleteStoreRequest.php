<?php

namespace App\Http\Requests\Vendor;

use App\Http\Requests\Concerns\ValidatesStoreInput;
use Illuminate\Foundation\Http\FormRequest;

class DeleteStoreRequest extends FormRequest
{
    use ValidatesStoreInput;

    /**
     * No rules on purpose: DeleteStore compares the address with the locked store, after the checks
     * that come before it, and a rule here would answer first.
     *
     * @return array{}
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * The address sent to confirm the delete, in its stored form, or null without one.
     */
    public function confirmedSlug(): ?string
    {
        $slug = $this->input('slug');

        return is_string($slug) ? $this->normalizeSlug($slug) : null;
    }
}
