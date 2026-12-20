<?php

namespace App\Support;

use RuntimeException;

/**
 * Addresses of frontend pages, for links in emails. They start with FRONTEND_URL only: a forged
 * Host header must never decide where a password reset token is sent.
 */
final class FrontendUrl
{
    /**
     * @param  array<string, string>  $query
     *
     * @throws RuntimeException when FRONTEND_URL is not set
     */
    public static function to(string $path, #[\SensitiveParameter] array $query = []): string
    {
        $origin = rtrim((string) config('app.frontend_url'), '/');

        if ($origin === '') {
            throw new RuntimeException('FRONTEND_URL is not configured, so the email has no link to send.');
        }

        return $origin.$path.($query === [] ? '' : '?'.http_build_query($query));
    }
}
