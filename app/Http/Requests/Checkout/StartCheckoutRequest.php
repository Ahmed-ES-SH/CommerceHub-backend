<?php

namespace App\Http\Requests\Checkout;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The only checkout input is the shipping address (data-model.md `Order.shipping_address`); items
 * and prices come from the database cart.
 */
class StartCheckoutRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'shipping_address' => ['required', 'array:recipient_name,line1,line2,city,state,postal_code,country,phone'],
            'shipping_address.recipient_name' => ['required', 'string', 'max:120'],
            'shipping_address.line1' => ['required', 'string', 'max:255'],
            'shipping_address.line2' => ['nullable', 'string', 'max:255'],
            'shipping_address.city' => ['required', 'string', 'max:120'],
            'shipping_address.state' => ['nullable', 'string', 'max:120'],
            'shipping_address.postal_code' => ['required', 'string', 'max:20'],
            'shipping_address.country' => ['required', 'string', 'regex:/^[A-Z]{2}$/'],
            'shipping_address.phone' => ['nullable', 'string', 'max:30'],
        ];
    }

    /**
     * The address without the optional fields left empty.
     *
     * @return array<string, string>
     */
    public function shippingAddress(): array
    {
        return array_filter($this->validated('shipping_address'), fn (?string $value): bool => $value !== null);
    }
}
