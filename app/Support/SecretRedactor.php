<?php

namespace App\Support;

/**
 * Removes secrets from text that is stored or shown to admins: Stripe keys and webhook secrets,
 * bearer tokens and card-like numbers (constitution V: logs and alerts never contain secrets).
 */
final class SecretRedactor
{
    private const PATTERNS = [
        '/\b(?:sk|rk|pk)_(?:test|live)_[A-Za-z0-9]+/',
        '/\bwhsec_[A-Za-z0-9]+/',
        '/\b(?:pi|seti|cs)_[A-Za-z0-9]+_secret_[A-Za-z0-9]+/',
        '/\bBearer\s+\S+/i',
        '/\b(?:\d[ -]?){12,18}\d\b/',
    ];

    public static function redact(string $text): string
    {
        return preg_replace(self::PATTERNS, '[redacted]', $text);
    }
}
