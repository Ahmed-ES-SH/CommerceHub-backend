<?php

namespace App\Domain\Newsletter\Support;

use Illuminate\Encryption\MissingAppKeyException;
use Illuminate\Support\Str;

/**
 * The signature of an unsubscribe link (contracts/public.md §Newsletter): an HMAC over a fixed
 * label, the store's id and the lower-cased email. A link never expires, so the keys that the app
 * had before are accepted too.
 */
final class UnsubscribeSignature
{
    private const string LABEL = 'newsletter-unsubscribe';

    public static function sign(int $storeId, #[\SensitiveParameter] string $email): string
    {
        return self::signWith(self::currentKey(), $storeId, $email);
    }

    public static function isValid(int $storeId, #[\SensitiveParameter] string $email, #[\SensitiveParameter] string $signature): bool
    {
        foreach ([self::currentKey(), ...config('app.previous_keys')] as $key) {
            if (hash_equals(self::signWith($key, $storeId, $email), $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * With an empty key anyone could sign a link, so none is made or accepted then.
     */
    private static function currentKey(): string
    {
        return config('app.key') ?: throw new MissingAppKeyException;
    }

    private static function signWith(#[\SensitiveParameter] string $key, int $storeId, #[\SensitiveParameter] string $email): string
    {
        // The label and the id hold no line break, so no other values give the same text.
        return hash_hmac('sha256', implode("\n", [self::LABEL, $storeId, Str::lower($email)]), $key);
    }
}
