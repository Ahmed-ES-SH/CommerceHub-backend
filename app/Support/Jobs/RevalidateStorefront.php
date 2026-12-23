<?php

namespace App\Support\Jobs;

use App\Domain\Stores\Models\Store;
use App\Support\SecretRedactor;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks the Next.js frontend to drop cached storefront pages by tag (FR-016, research R12). A
 * second dispatch for the same target while one is still waiting is dropped: that is the 10 s
 * debounce, and nothing is lost because the store tag covers all of that store's pages. The lock
 * is released when the job starts, so a change saved while the frontend is being called queues
 * another refresh instead of being dropped.
 */
#[Tries(3)]
#[Backoff(5, 15)]
#[UniqueFor(10)]
class RevalidateStorefront implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const string PlatformHome = 'platform-home';

    /**
     * @param  list<string>  $tags
     */
    private function __construct(public readonly string $target, public readonly array $tags)
    {
        $this->afterCommit();
    }

    public static function forStore(Store $store): self
    {
        return new self("store:{$store->id}", ["store:{$store->id}"]);
    }

    public static function forPlatformHome(): self
    {
        return new self(self::PlatformHome, ['featured', 'store-directory']);
    }

    public function uniqueId(): string
    {
        return $this->target;
    }

    /**
     * @throws RequestException so the queue retries
     */
    public function handle(): void
    {
        $url = config('services.revalidate.url');

        if (blank($url)) {
            return;
        }

        Http::withToken((string) config('services.revalidate.secret'))
            ->timeout(5)
            ->post($url, ['tags' => $this->tags])
            ->throw();
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Storefront revalidation failed after every retry.', [
            'tags' => $this->tags,
            'error' => SecretRedactor::redact($exception?->getMessage() ?? ''),
        ]);
    }
}
