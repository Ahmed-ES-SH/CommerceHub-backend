<?php

namespace App\Http\Requests\Vendor;

use App\Domain\StorePages\Support\PageLimits;
use App\Domain\StorePages\Support\SectionSchemas;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The body of a draft save (contracts/vendor.md §Saving the draft). The sections are turned into
 * their stored form first, and that form is what is validated and saved.
 */
class SavePageDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $sections = $this->input('sections');
        // More than the limit is refused as a whole, without checking each one.
        $sectionRules = is_array($sections) && count($sections) <= PageLimits::MAX_SECTIONS
            ? SectionSchemas::rules($sections)
            : [];

        return [
            'draft_version_seen' => ['required', 'integer:strict'],
            'sections' => ['bail', 'present', 'array', 'max:'.PageLimits::MAX_SECTIONS],
            ...$sectionRules,
        ];
    }

    /** @return list<array{id: string, type: string, props: array<string, mixed>}> in the stored form */
    public function sections(): array
    {
        return $this->input('sections');
    }

    protected function prepareForValidation(): void
    {
        // `{}` and `[]` decode to the same PHP array, and only a list may replace the draft.
        $isObject = is_object(data_get(json_decode($this->getContent()), 'sections'));

        $this->merge(['sections' => $isObject ? null : SectionSchemas::storedForm($this->input('sections'))]);
    }
}
