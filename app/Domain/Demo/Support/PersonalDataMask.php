<?php

namespace App\Domain\Demo\Support;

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
            'recipient_name' => self::name($address['recipient_name']),
            ...array_intersect_key($address, array_flip(self::VisibleAddressParts)),
        ];
    }

    /**
     * The first letter of each word and dots, for example `O••• K•••`.
     */
    private static function name(string $name): string
    {
        $words = preg_split('/\s+/u', $name, flags: PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_map(static fn (string $word): string => mb_substr($word, 0, 1).self::Dots, $words));
    }
}
