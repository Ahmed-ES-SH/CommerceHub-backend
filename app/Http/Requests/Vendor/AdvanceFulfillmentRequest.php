<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Orders\Enums\FulfillmentStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The delivery step the seller asks for (contracts/vendor.md §Moving delivery on). Whether the order
 * can take that step is decided later, from the locked order.
 */
class AdvanceFulfillmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            // Where a delivery starts is not a step that can be asked for.
            'to' => ['required', Rule::enum(FulfillmentStatus::class)->except(FulfillmentStatus::Unfulfilled)],
        ];
    }

    public function step(): FulfillmentStatus
    {
        return $this->enum('to', FulfillmentStatus::class);
    }
}
