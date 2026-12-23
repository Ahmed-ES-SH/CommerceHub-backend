<?php

namespace App\Domain\Demo\Support;

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;

/**
 * Hides people's data from the demo logins, which anyone can use (FR-049, research R22,
 * data-model.md §Hidden personal data for demo viewers).
 */
final class PersonalDataMask
{
    /**
     * The same for every word, so a hidden name does not tell how long it is.
     */
    private const string Dots = '•••';

    private const array VisibleAddressParts = ['city', 'country'];

    /**
     * The address of an order the viewer placed. Everyone signed in with a demo login shares its
     * orders, so they see only the city, the country and a hidden name.
     *
     * @param  array<string, string>  $address  data-model.md `Order.shipping_address`
     * @return array<string, string>
     */
    public static function ownShippingAddress(User $viewer, array $address): array
    {
        if ($viewer->demo_role === null) {
            return $address;
        }

        return [
            'recipient_name' => self::hiddenName($address['recipient_name']),
            ...array_intersect_key($address, array_flip(self::VisibleAddressParts)),
        ];
    }

    /**
     * The person's name as the viewer may see it.
     */
    public static function name(User $viewer, User $person): string
    {
        return self::hides($viewer, $person) ? self::hiddenName($person->name) : $person->name;
    }

    /**
     * The person's email as the viewer may see it; a hidden one looks like `o•••@•••`.
     */
    public static function email(User $viewer, User $person): string
    {
        return self::hides($viewer, $person)
            ? mb_substr($person->email, 0, 1).self::Dots.'@'.self::Dots
            : $person->email;
    }

    public static function hides(User $viewer, User $person): bool
    {
        return self::hidesRealPeople($viewer) && ! $person->is_demo;
    }

    /**
     * Whether everyone who is not `is_demo` is hidden from the viewer. A search has to ask this too,
     * so that it never matches what the viewer may not see.
     */
    public static function hidesRealPeople(User $viewer): bool
    {
        return in_array($viewer->demo_role, [DemoRole::Admin, DemoRole::Vendor], true);
    }

    /**
     * The first letter of each word and dots, for example `O••• K•••`.
     */
    private static function hiddenName(string $name): string
    {
        $words = preg_split('/\s+/u', $name, flags: PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_map(static fn (string $word): string => mb_substr($word, 0, 1).self::Dots, $words));
    }
}
