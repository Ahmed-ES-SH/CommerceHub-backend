<?php

namespace App\Http\Requests\Admin;

use App\Domain\Ledger\Data\NewPayout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The body of a payout to record (contracts/admin.md §Recording a payout). The global middleware has
 * already trimmed the texts and turned empty ones into null.
 */
class RecordPayoutRequest extends FormRequest
{
    /**
     * `integer:strict` takes JSON integers only, so no string, boolean or fraction passes for money.
     * A number too big for a bigint column is decoded as a fraction, so it is refused too.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'amount_cents' => ['required', 'integer:strict', 'min:1'],
            'paid_out_cents_seen' => ['required', 'integer:strict', 'min:0'],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function newPayout(): NewPayout
    {
        return new NewPayout(
            amountCents: $this->validated('amount_cents'),
            paidOutCentsSeen: $this->validated('paid_out_cents_seen'),
            reference: $this->validated('reference'),
            note: $this->validated('note'),
        );
    }
}
