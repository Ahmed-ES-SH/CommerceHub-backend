<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The language of an email someone asks for: that of the page they are on, which the BFF sends in
 * Accept-Language (PRD US-I18N-06 AC4).
 */
final class EmailLocale
{
    /**
     * The first one is used for every other language.
     */
    private const array SUPPORTED = ['en', 'ar'];

    public static function of(Request $request): string
    {
        return $request->getPreferredLanguage(self::SUPPORTED);
    }
}
