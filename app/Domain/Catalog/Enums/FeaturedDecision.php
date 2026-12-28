<?php

namespace App\Domain\Catalog\Enums;

/**
 * What a platform admin can decide about a product on the home page (contracts/admin.md §Deciding):
 * which featured statuses each decision starts from, where it leads and what follows from it.
 */
enum FeaturedDecision: string
{
    case Approve = 'approve';
    case Reject = 'reject';
    case Feature = 'feature';
    case Unfeature = 'unfeature';

    public function canStartFrom(FeaturedStatus $from): bool
    {
        return in_array($from, match ($this) {
            self::Approve, self::Reject => [FeaturedStatus::Nominated],
            self::Feature => [FeaturedStatus::None, FeaturedStatus::Nominated, FeaturedStatus::Rejected],
            self::Unfeature => [FeaturedStatus::Approved],
        }, true);
    }

    public function leadsTo(): FeaturedStatus
    {
        return match ($this) {
            self::Approve, self::Feature => FeaturedStatus::Approved,
            self::Reject => FeaturedStatus::Rejected,
            self::Unfeature => FeaturedStatus::None,
        };
    }

    /**
     * Whether the decision puts the product on the home page. Only a product on sale can go there.
     */
    public function putsOnHomePage(): bool
    {
        return $this->leadsTo() === FeaturedStatus::Approved;
    }

    /**
     * A rejected request was never on the home page, so it changes no public page.
     */
    public function changesHomePage(): bool
    {
        return $this !== self::Reject;
    }
}
