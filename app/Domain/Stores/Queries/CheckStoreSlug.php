<?php

namespace App\Domain\Stores\Queries;

use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Support\StoreLimits;

/**
 * Tells whether a web address is free and, when it isn't, offers the first free `address-2`,
 * `address-3`, … (US-STORE-01). Only a hint: opening the store decides.
 */
class CheckStoreSlug
{
    private const int CandidatesPerQuery = 50;

    /**
     * @param  string  $slug  a well-formed address, as it would be stored
     * @return array{slug: string, available: bool, suggestion: ?string}
     */
    public function handle(string $slug): array
    {
        $available = Store::query()->where('slug', $slug)->doesntExist();

        return [
            'slug' => $slug,
            'available' => $available,
            'suggestion' => $available ? null : $this->firstFreeNumbered($slug),
        ];
    }

    /**
     * Candidates are looked up a batch at a time, so a popular address costs a query per batch, not
     * one per number. Exact matches keep LIKE wildcards and numbers inside the address out of it.
     */
    private function firstFreeNumbered(string $slug): string
    {
        for ($first = 2; ; $first += self::CandidatesPerQuery) {
            $candidates = array_map(
                fn (int $number): string => $this->numbered($slug, $number),
                range($first, $first + self::CandidatesPerQuery - 1),
            );
            $free = array_diff($candidates, Store::query()->whereIn('slug', $candidates)->pluck('slug')->all());

            if ($free !== []) {
                return reset($free);
            }
        }
    }

    /**
     * The address with a number, shortened to fit. A hyphen left at the cut is dropped, or the
     * result would hold a double hyphen.
     */
    private function numbered(string $slug, int $number): string
    {
        $suffix = "-{$number}";

        return rtrim(substr($slug, 0, StoreLimits::MAX_SLUG_LENGTH - strlen($suffix)), '-').$suffix;
    }
}
