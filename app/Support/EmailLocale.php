<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The language of the page someone is on, which the BFF sends in Accept-Language. The emails they ask
 * for are written in it (PRD US-I18N-06 AC4), Stripe sends them back to the page in it, and so is the
 * default landing page of a store they open. Registering saves it as the account's language.
 */
final class EmailLocale
{
    /**
     * The first one is used for every other language.
     */
    public const array SUPPORTED = ['en', 'ar'];

    public static function of(Request $request): string
    {
        return $request->getPreferredLanguage(self::SUPPORTED);
    }
}
