<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Catalog\Support\CatalogLimits;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ProductStockAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'changes' => ['required', 'list', 'max:'.CatalogLimits::MAX_VARIANTS],
            'changes.*.variant_id' => ['required', 'integer', 'distinct'],
            'changes.*.delta' => ['required', 'integer', 'not_in:0', 'between:-'.CatalogLimits::MAX_STOCK.','.CatalogLimits::MAX_STOCK],
            'changes.*.on_hand_seen' => ['required', 'integer', 'min:0'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['changes.*.delta.not_in' => 'A stock adjustment must change on_hand.'];
    }

    /** @return array<int, array{delta: int, on_hand_seen: int}> keyed by variant id */
    public function changesByVariantId(): array
    {
        $changes = [];

        foreach ($this->validated('changes') as $change) {
            $changes[(int) $change['variant_id']] = [
                'delta' => (int) $change['delta'],
                'on_hand_seen' => (int) $change['on_hand_seen'],
            ];
        }

        return $changes;
    }
}
