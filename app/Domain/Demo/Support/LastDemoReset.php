<?php

namespace App\Domain\Demo\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * When the demo was last reset with success, which the scheduled retries ask. A run that died leaves no
 * trace, and a flushed cache only costs one more run.
 */
class LastDemoReset
{
    private const string Key = 'demo:reset:succeeded-at';

    public static function record(): void
    {
        Cache::forever(self::Key, now()->getTimestamp());
    }

    public static function succeededSince(CarbonInterface $moment): bool
    {
        return Cache::get(self::Key, 0) >= $moment->getTimestamp();
    }
}
