<?php

namespace App\Http\Requests\Cart;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Guest cart lines: ids and quantities only, never prices (FR-020). An empty cart is valid.
 */
class CartLinesRequest extends FormRequest
{
    private const int MaxLines = 50;

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'items' => ['present', 'list', 'max:'.self::MaxLines],
            'items.*.variant_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'between:1,'.config('commerce.cart_max_quantity')],
        ];
    }

    /**
     * @return array<int, int> variant id => quantity
     */
    public function quantities(): array
    {
        $quantities = [];

        foreach ($this->validated('items') as $line) {
            $quantities[(int) $line['variant_id']] = (int) $line['quantity'];
        }

        return $quantities;
    }
}
