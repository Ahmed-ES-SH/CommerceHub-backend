<?php

namespace App\Http\Requests\Newsletter;

use App\Domain\Newsletter\Support\UnsubscribeSignature;
use App\Http\Requests\Concerns\NormalizesEmail;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The three values of an unsubscribe link (contracts/public.md §Newsletter). What we didn't sign is
 * refused here with `403`, never `422`, before the database is asked anything.
 */
class UnsubscribeLinkRequest extends FormRequest
{
    use NormalizesEmail;

    /**
     * All three are strings, as a link carries them, and the store's id is written one way only.
     */
    public function authorize(): bool
    {
        $store = $this->input('store');
        $email = $this->input('email');
        $signature = $this->input('signature');

        return is_string($store) && preg_match('/^[1-9][0-9]*\z/', $store) === 1
            && is_string($email) && is_string($signature)
            && UnsubscribeSignature::isValid((int) $store, $email, $signature);
    }

    public function storeId(): int
    {
        return (int) $this->input('store');
    }

    public function email(): string
    {
        return $this->input('email');
    }
}
