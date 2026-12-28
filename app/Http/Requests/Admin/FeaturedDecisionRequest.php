<?php

namespace App\Http\Requests\Admin;

use App\Domain\Catalog\Enums\FeaturedDecision;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FeaturedDecisionRequest extends FormRequest
{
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
            'decision' => ['required', Rule::enum(FeaturedDecision::class)],
        ];
    }

    public function decision(): FeaturedDecision
    {
        return $this->enum('decision', FeaturedDecision::class);
    }
}
