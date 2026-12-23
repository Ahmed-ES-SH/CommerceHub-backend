<?php

namespace App\Domain\Stores\Support;

/**
 * Input limits of the store (data-model.md §Store, FR-005): the name is at most 20 characters, the
 * description at most 2000 and the web address at most 80. The hero subheading of the default
 * landing page follows the section limit of the page builder (data-model.md §StorePage).
 */
final class StoreLimits
{
    public const int MAX_NAME_LENGTH = 20;

    public const int MAX_DESCRIPTION_LENGTH = 2000;

    public const int MAX_SLUG_LENGTH = 80;

    public const int MAX_HERO_SUBHEADING_LENGTH = 240;
}
